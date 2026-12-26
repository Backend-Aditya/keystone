# What runs, and which secrets each task may read. A task has its own role, so it cannot fetch anything else.
locals {
  workers = {
    relay                  = { command = ["events:relay"], secrets = ["app-key", "database-app", "database-relay", "kafka"] }
    consumer-activity      = { command = ["events:consume", "activity"], secrets = ["app-key", "database-app", "kafka"] }
    consumer-usage         = { command = ["events:consume", "usage"], secrets = ["app-key", "database-app", "kafka"] }
    consumer-notifications = { command = ["events:consume", "notifications"], secrets = ["app-key", "database-app", "kafka"] }
    consumer-audit         = { command = ["events:consume", "audit"], secrets = ["app-key", "database-app", "kafka", "audit-key"] }
    # Prunes and verifies events for every tenant.
    scheduler = { command = ["schedule:work"], secrets = ["app-key", "database-app", "database-relay", "redis", "audit-key"] }
  }

  # Run by infra/deploy.sh, and end by themselves.
  one_off_tasks = {
    prepare = { command = ["db:prepare"], secrets = ["app-key", "database-app", "database-owner", "database-relay", "database-admin"] }
    migrate = { command = ["migrate", "--database=pgsql_owner", "--force"], secrets = ["app-key", "database-owner"] }
  }

  web = { web = { command = [], secrets = ["app-key", "database-app", "passport", "redis"] } }

  tasks = merge(local.web, local.workers, local.one_off_tasks)

  secret_arns = { for name, secret in aws_secretsmanager_secret.this : name => secret.arn }

  # The variables that each secret becomes.
  secret_variables = {
    app-key        = { APP_KEY = local.secret_arns.app-key }
    audit-key      = { AUDIT_KEY = local.secret_arns.audit-key }
    database-app   = { DB_PASSWORD = local.secret_arns.database-app }
    database-owner = { DB_OWNER_PASSWORD = local.secret_arns.database-owner }
    database-relay = { DB_RELAY_PASSWORD = local.secret_arns.database-relay }
    database-admin = { DB_ADMIN_PASSWORD = local.secret_arns.database-admin }
    redis          = { REDIS_PASSWORD = local.secret_arns.redis }
    passport = {
      PASSPORT_PRIVATE_KEY = "${local.secret_arns.passport}:private::"
      PASSPORT_PUBLIC_KEY  = "${local.secret_arns.passport}:public::"
    }
    kafka = {
      KAFKA_USERNAME = "${local.secret_arns.kafka}:username::"
      KAFKA_PASSWORD = "${local.secret_arns.kafka}:password::"
    }
  }

  environment = {
    APP_NAME                  = "Keystone"
    APP_ENV                   = "production"
    APP_DEBUG                 = "false"
    APP_URL                   = "https://${aws_cloudfront_distribution.this.domain_name}"
    TRUSTED_PROXIES           = var.vpc_cidr
    LOG_CHANNEL               = "stderr"
    LOG_LEVEL                 = "info"
    SESSION_SECURE_COOKIE     = "true"
    DB_DATABASE               = "keystone"
    DB_HOST                   = "127.0.0.1"
    DB_PORT                   = "6432"
    DB_ADMIN_HOST             = aws_db_instance.this.address
    DB_ADMIN_USERNAME         = "keystone_admin"
    DB_OWNER_HOST             = aws_db_instance.this.address
    DB_RELAY_HOST             = aws_db_instance.this.address
    DB_REPLICA_HOST           = local.production ? aws_db_instance.replica[0].address : ""
    DB_REPLICA_PORT           = "5432"
    DB_DIRECT_SSLMODE         = "require"
    REDIS_HOST                = "tls://${aws_elasticache_replication_group.this.primary_endpoint_address}"
    KAFKA_BROKERS             = aws_msk_cluster.this.bootstrap_brokers_sasl_scram
    KAFKA_SECURITY_PROTOCOL   = "SASL_SSL"
    KAFKA_MECHANISM           = "SCRAM-SHA-512"
    OCTANE_WORKERS            = local.production ? "8" : "4"
    OTEL_PHP_AUTOLOAD_ENABLED = "false"
  }

  app_containers = {
    for name, task in local.tasks : name => {
      image       = var.image
      command     = task.command
      essential   = true
      environment = [for key, value in local.environment : { name = key, value = value }]
      secrets     = flatten([for secret in task.secrets : [for key, arn in local.secret_variables[secret] : { name = key, valueFrom = arn }]])
      # Laravel writes its cached configuration when it starts.
      readonlyRootFilesystem = false
      # Longer than the longest request or event, and the most that Fargate allows.
      stopTimeout = 120
      # A task that ends by itself must not start again.
      restartPolicy                          = { enabled = !contains(keys(local.one_off_tasks), name) }
      portMappings                           = name == "web" ? [{ containerPort = 8000 }, { containerPort = 9100 }] : []
      healthCheck                            = name == "web" ? { command = ["CMD", "curl", "-fsS", "-o", "/dev/null", "http://127.0.0.1:9100/up"], interval = 10, retries = 3, startPeriod = 60, timeout = 5 } : null
      dependsOn                              = contains(keys(local.one_off_tasks), name) ? [] : [{ containerName = "pgbouncer", condition = "HEALTHY" }]
      cloudwatch_log_group_retention_in_days = local.production ? 90 : 7
    }
  }

  # Beside every task that uses the app's role, because the app relies on its transaction pooling.
  pgbouncer = {
    image     = "docker.io/edoburu/pgbouncer:v1.26.2-p0"
    essential = true
    environment = [for key, value in {
      DB_HOST            = aws_db_instance.this.address
      DB_USER            = "keystone_app"
      AUTH_TYPE          = "scram-sha-256"
      POOL_MODE          = "transaction"
      LISTEN_PORT        = "6432"
      SERVER_TLS_SSLMODE = "require"
    } : { name = key, value = value }]
    secrets                = [{ name = "DB_PASSWORD", valueFrom = local.secret_arns.database-app }]
    readonlyRootFilesystem = false
    # Outlives the app: containers stop in the reverse order of "dependsOn".
    stopTimeout                            = 120
    portMappings                           = []
    healthCheck                            = { command = ["CMD-SHELL", "nc -z 127.0.0.1 6432"], interval = 5, retries = 5, startPeriod = 5, timeout = 3 }
    cloudwatch_log_group_retention_in_days = 7
  }

  containers = {
    for name, container in local.app_containers : name => merge(
      { app = container },
      contains(keys(local.one_off_tasks), name) ? {} : { pgbouncer = local.pgbouncer },
    )
  }
}

module "cluster" {
  source  = "terraform-aws-modules/ecs/aws//modules/cluster"
  version = "7.9.0"

  name                                   = var.name
  cloudwatch_log_group_retention_in_days = 7
}

module "worker" {
  source   = "terraform-aws-modules/ecs/aws//modules/service"
  version  = "7.9.0"
  for_each = merge(local.workers, local.one_off_tasks)

  name   = "${var.name}-${each.key}"
  family = "${var.name}-${each.key}"
  # Role names with a random ending would be too long.
  task_exec_iam_role_use_name_prefix = false
  tasks_iam_role_use_name_prefix     = false
  cluster_arn                        = module.cluster.arn
  cpu                                = 256
  memory                             = 512

  create_service = !contains(keys(local.one_off_tasks), each.key)
  # infra/deploy.sh starts them, after the first migration, and then decides about their version.
  desired_count                  = 0
  ignore_task_definition_changes = true
  enable_autoscaling             = false
  # Two relays, or two schedulers, would do no harm: events are applied once, and tasks are cheap to repeat.
  deployment_minimum_healthy_percent = 100
  deployment_maximum_percent         = 200
  deployment_circuit_breaker         = { enable = true, rollback = true }

  container_definitions    = local.containers[each.key]
  task_exec_secret_arns    = [for secret in each.value.secrets : local.secret_arns[secret]]
  task_exec_iam_statements = local.decrypt_secrets

  subnet_ids            = module.vpc.private_subnets
  create_security_group = false
  security_group_ids    = [aws_security_group.this["tasks"].id]
}

locals {
  decrypt_secrets = [{ sid = "DecryptSecrets", actions = ["kms:Decrypt"], resources = [aws_kms_key.secrets.arn] }]

  web_deployment = {
    strategy             = "BLUE_GREEN"
    bake_time_in_minutes = local.production ? 15 : 5
  }

  web_alarms = {
    enable      = true
    rollback    = true
    alarm_names = [for key in ["errors", "slow", "unreachable"] : aws_cloudwatch_metric_alarm.this[key].alarm_name]
  }
}

module "web" {
  source  = "terraform-aws-modules/ecs/aws//modules/service"
  version = "7.9.0"

  name   = "${var.name}-web"
  family = "${var.name}-web"
  # Role names with a random ending would be too long.
  task_exec_iam_role_use_name_prefix = false
  tasks_iam_role_use_name_prefix     = false
  cluster_arn                        = module.cluster.arn
  cpu                                = local.production ? 1024 : 512
  memory                             = local.production ? 2048 : 1024

  desired_count                     = 0
  ignore_task_definition_changes    = true
  health_check_grace_period_seconds = 60
  deployment_configuration          = local.web_deployment
  deployment_circuit_breaker        = { enable = true, rollback = true }
  alarms                            = local.web_alarms

  load_balancer = {
    app = {
      container_name   = "app"
      container_port   = 8000
      target_group_arn = aws_lb_target_group.this["blue"].arn
      advanced_configuration = {
        alternate_target_group_arn = aws_lb_target_group.this["green"].arn
        production_listener_rule   = aws_lb_listener_rule.production.arn
        test_listener_rule         = aws_lb_listener_rule.test.arn
      }
    }
  }

  # Below. The module would take desired_count as the minimum, which is 0.
  enable_autoscaling = false

  container_definitions    = local.containers.web
  task_exec_secret_arns    = [for secret in local.web.web.secrets : local.secret_arns[secret]]
  task_exec_iam_statements = local.decrypt_secrets

  subnet_ids            = module.vpc.private_subnets
  create_security_group = false
  security_group_ids    = [aws_security_group.this["tasks"].id]
}

resource "aws_appautoscaling_target" "web" {
  service_namespace  = "ecs"
  resource_id        = "service/${var.name}/${module.web.name}"
  scalable_dimension = "ecs:service:DesiredCount"
  min_capacity       = local.production ? 2 : 1
  max_capacity       = local.production ? 6 : 2
}

resource "aws_appautoscaling_policy" "cpu" {
  name               = "${var.name}-cpu"
  policy_type        = "TargetTrackingScaling"
  service_namespace  = aws_appautoscaling_target.web.service_namespace
  resource_id        = aws_appautoscaling_target.web.resource_id
  scalable_dimension = aws_appautoscaling_target.web.scalable_dimension

  target_tracking_scaling_policy_configuration {
    target_value       = 60
    scale_in_cooldown  = 300
    scale_out_cooldown = 60

    predefined_metric_specification {
      predefined_metric_type = "ECSServiceAverageCPUUtilization"
    }
  }
}

# AWS's own metric for requests per task does not work with blue-green deployments.
resource "aws_appautoscaling_policy" "requests" {
  name               = "${var.name}-requests"
  policy_type        = "TargetTrackingScaling"
  service_namespace  = aws_appautoscaling_target.web.service_namespace
  resource_id        = aws_appautoscaling_target.web.resource_id
  scalable_dimension = aws_appautoscaling_target.web.scalable_dimension

  target_tracking_scaling_policy_configuration {
    # Per minute. A first guess: tune it with a load test on AWS.
    target_value       = 3000
    scale_in_cooldown  = 300
    scale_out_cooldown = 60

    customized_metric_specification {
      metrics {
        id          = "requests"
        return_data = false

        metric_stat {
          stat = "Sum"

          metric {
            namespace   = "AWS/ApplicationELB"
            metric_name = "RequestCount"

            dimensions {
              name  = "LoadBalancer"
              value = aws_lb.this.arn_suffix
            }
          }
        }
      }

      metrics {
        id          = "tasks"
        return_data = false

        metric_stat {
          stat = "Average"

          metric {
            namespace   = "ECS/ContainerInsights"
            metric_name = "RunningTaskCount"

            dimensions {
              name  = "ClusterName"
              value = var.name
            }
            dimensions {
              name  = "ServiceName"
              value = module.web.name
            }
          }
        }
      }

      metrics {
        id          = "per_task"
        expression  = "requests / tasks"
        return_data = true
      }
    }
  }
}
