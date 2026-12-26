# Runs without an AWS account: every AWS answer is made up. It proves what Terraform asks for, not that AWS accepts it.
mock_provider "aws" {
  mock_ephemeral "aws_secretsmanager_secret_version" {
    defaults = { secret_string = "a-made-up-password-for-the-cache" }
  }
  mock_data "aws_iam_policy_document" {
    defaults = { json = "{}" }
  }
  mock_data "aws_caller_identity" {
    defaults = { account_id = "123456789012" }
  }
  mock_data "aws_partition" {
    defaults = { partition = "aws" }
  }
  mock_data "aws_availability_zones" {
    defaults = { names = ["ap-south-1a", "ap-south-1b", "ap-south-1c"] }
  }
  mock_resource "aws_iam_role" {
    defaults = { arn = "arn:aws:iam::123456789012:role/mock" }
  }
  mock_resource "aws_iam_policy" {
    defaults = { arn = "arn:aws:iam::123456789012:policy/mock" }
  }
  mock_resource "aws_lb" {
    defaults = { arn = "arn:aws:elasticloadbalancing:ap-south-1:123456789012:loadbalancer/app/mock/1", arn_suffix = "app/mock/1" }
  }
  mock_resource "aws_lb_target_group" {
    defaults = { arn = "arn:aws:elasticloadbalancing:ap-south-1:123456789012:targetgroup/mock/1", arn_suffix = "targetgroup/mock/1" }
  }
  mock_resource "aws_lb_listener" {
    defaults = { arn = "arn:aws:elasticloadbalancing:ap-south-1:123456789012:listener/app/mock/1/1" }
  }
  mock_resource "aws_lb_listener_rule" {
    defaults = { arn = "arn:aws:elasticloadbalancing:ap-south-1:123456789012:listener-rule/app/mock/1/1/1" }
  }
  mock_resource "aws_kms_key" {
    defaults = { arn = "arn:aws:kms:ap-south-1:123456789012:key/mock" }
  }
  mock_resource "aws_msk_cluster" {
    defaults = {
      arn                          = "arn:aws:kafka:ap-south-1:123456789012:cluster/mock/1"
      bootstrap_brokers_sasl_scram = "b-1.mock:9096,b-2.mock:9096"
    }
  }
  mock_resource "aws_msk_configuration" {
    defaults = { arn = "arn:aws:kafka:ap-south-1:123456789012:configuration/mock/1", latest_revision = 1 }
  }
  mock_resource "aws_sns_topic" {
    defaults = { arn = "arn:aws:sns:ap-south-1:123456789012:mock" }
  }
  mock_resource "aws_ecs_cluster" {
    defaults = { arn = "arn:aws:ecs:ap-south-1:123456789012:cluster/mock" }
  }
  mock_resource "aws_ecs_task_definition" {
    defaults = { arn = "arn:aws:ecs:ap-south-1:123456789012:task-definition/mock:1" }
  }
  mock_resource "aws_db_instance" {
    defaults = {
      arn = "arn:aws:rds:ap-south-1:123456789012:db:mock"
    }
  }
}

mock_provider "random" {}
mock_provider "tls" {}
mock_provider "time" {}

override_resource {
  target = aws_secretsmanager_secret.this["database-admin"]
  values = { arn = "arn:aws:secretsmanager:ap-south-1:123456789012:secret:database-admin" }
}

# Each secret needs an address of its own, or the tests could not tell them apart.
override_resource {
  target = aws_secretsmanager_secret.this["app-key"]
  values = { arn = "arn:aws:secretsmanager:ap-south-1:123456789012:secret:app-key" }
}
override_resource {
  target = aws_secretsmanager_secret.this["passport"]
  values = { arn = "arn:aws:secretsmanager:ap-south-1:123456789012:secret:passport" }
}
override_resource {
  target = aws_secretsmanager_secret.this["audit-key"]
  values = { arn = "arn:aws:secretsmanager:ap-south-1:123456789012:secret:audit-key" }
}
override_resource {
  target = aws_secretsmanager_secret.this["database-app"]
  values = { arn = "arn:aws:secretsmanager:ap-south-1:123456789012:secret:database-app" }
}
override_resource {
  target = aws_secretsmanager_secret.this["database-owner"]
  values = { arn = "arn:aws:secretsmanager:ap-south-1:123456789012:secret:database-owner" }
}
override_resource {
  target = aws_secretsmanager_secret.this["database-relay"]
  values = { arn = "arn:aws:secretsmanager:ap-south-1:123456789012:secret:database-relay" }
}
override_resource {
  target = aws_secretsmanager_secret.this["redis"]
  values = { arn = "arn:aws:secretsmanager:ap-south-1:123456789012:secret:redis" }
}
override_resource {
  target = aws_secretsmanager_secret.this["kafka"]
  values = { arn = "arn:aws:secretsmanager:ap-south-1:123456789012:secret:kafka" }
}

variables {
  name           = "keystone-staging"
  environment    = "staging"
  image          = "123456789012.dkr.ecr.ap-south-1.amazonaws.com/keystone@sha256:0000000000000000000000000000000000000000000000000000000000000000"
  github_subject = "repo:Backend-Aditya@143249966/keystone@1508519564"
  registry_arn   = "arn:aws:ecr:ap-south-1:123456789012:repository/keystone"
  oidc_provider  = "arn:aws:iam::123456789012:oidc-provider/token.actions.githubusercontent.com"
  alarm_email    = "alarms@example.com"
}

run "data_is_private_and_encrypted" {
  assert {
    condition     = !aws_db_instance.this.publicly_accessible && aws_db_instance.this.storage_encrypted
    error_message = "The database must be private and encrypted."
  }
  assert {
    # AWS refuses a read replica of a database whose password RDS manages.
    condition     = aws_db_instance.this.manage_master_user_password == null && aws_db_instance.this.password_wo_version == 1
    error_message = "The administrator's password must come from Secrets Manager, without entering the state."
  }
  assert {
    condition     = aws_elasticache_replication_group.this.at_rest_encryption_enabled && aws_elasticache_replication_group.this.transit_encryption_enabled
    error_message = "The cache must be encrypted."
  }
  assert {
    condition     = aws_msk_cluster.this.encryption_info[0].encryption_in_transit[0].client_broker == "TLS" && aws_msk_cluster.this.client_authentication[0].sasl[0].scram && !aws_msk_cluster.this.client_authentication[0].unauthenticated
    error_message = "The brokers must require TLS and a password."
  }
  assert {
    condition     = aws_lb.this.internal
    error_message = "Only CloudFront may be public."
  }
}

run "nothing_accepts_the_internet" {
  assert {
    condition     = alltrue([for rule in aws_vpc_security_group_ingress_rule.this : rule.cidr_ipv4 == null && rule.cidr_ipv6 == null])
    error_message = "Name another security group or CloudFront's list as the source, never addresses."
  }
  assert {
    condition     = aws_cloudfront_distribution.this.default_cache_behavior[0].viewer_protocol_policy == "redirect-to-https"
    error_message = "Tokens must never travel unencrypted."
  }
}

run "each_task_gets_only_its_own_secrets" {
  assert {
    condition     = output.secrets_of_tasks.web == toset(["app-key", "database-app", "passport", "redis"])
    error_message = "Unexpected secrets in the web task."
  }
  assert {
    condition     = output.secrets_of_tasks.relay == toset(["app-key", "database-app", "database-relay", "kafka"])
    error_message = "Unexpected secrets in the relay."
  }
  assert {
    condition     = output.secrets_of_tasks.consumer-usage == toset(["app-key", "database-app", "kafka"])
    error_message = "Unexpected secrets in a consumer."
  }
  assert {
    condition     = [for task, secrets in output.secrets_of_tasks : task if contains(secrets, "audit-key")] == ["consumer-audit", "scheduler"]
    error_message = "Only the writer and the checker of the audit log may have its key."
  }
  assert {
    condition     = [for task, secrets in output.secrets_of_tasks : task if contains(secrets, "database-owner")] == ["migrate", "prepare"]
    error_message = "Only the one-off tasks may have the owner's password."
  }
  assert {
    condition     = [for task, secrets in output.secrets_of_tasks : task if contains(secrets, "database-admin")] == ["prepare"]
    error_message = "Only the first setup may have the administrator's password."
  }
  # What the containers receive, not only what the lists say.
  assert {
    condition     = !strcontains(jsonencode(local.containers.web), "database-owner") && strcontains(jsonencode(local.containers.migrate), "database-owner")
    error_message = "The lists and the containers differ."
  }
  # Values in "environment" can be read by anyone who can see the task.
  assert {
    condition = alltrue(flatten([for containers in local.containers : [for container in containers : [
      for variable in container.environment : length(regexall("PASSWORD|_KEY$|SECRET", variable.name)) == 0
    ]]]))
    error_message = "A secret is a plain variable."
  }
}

run "releases_can_be_undone" {
  assert {
    condition     = local.web_deployment.strategy == "BLUE_GREEN" && local.web_deployment.bake_time_in_minutes >= 5
    error_message = "The old version must stay ready for a while."
  }
  assert {
    condition     = local.web_alarms.enable && local.web_alarms.rollback && length(setsubtract(["keystone-staging-errors", "keystone-staging-slow", "keystone-staging-unreachable"], local.web_alarms.alarm_names)) == 0
    error_message = "Errors, slow answers and answers that never come must roll a release back."
  }
  assert {
    condition     = alltrue([for task in ["migrate", "prepare"] : !local.containers[task].app.restartPolicy.enabled])
    error_message = "ECS would repeat a migration that takes longer than 5 minutes."
  }
  assert {
    condition     = aws_lb_listener_rule.production.action[0].forward[0].target_group != null
    error_message = "The rule must name both target groups."
  }
}

run "the_caller_is_known" {
  # The load balancer must not add the address that CloudFront calls it from, which may be public.
  assert {
    condition     = aws_lb.this.xff_header_processing_mode == "preserve"
    error_message = "Limits would count CloudFront instead of the visitor."
  }
}

run "staging_is_cheap" {
  assert {
    condition     = !aws_db_instance.this.multi_az && length(aws_db_instance.replica) == 0 && !aws_db_instance.this.deletion_protection
    error_message = "Staging must be small, and easy to destroy."
  }
  assert {
    condition     = aws_db_instance.this.skip_final_snapshot && aws_secretsmanager_secret.this["app-key"].recovery_window_in_days == 0
    error_message = "Staging must leave nothing behind that costs money."
  }
}

run "production_survives_a_zone" {
  variables {
    name        = "keystone-production"
    environment = "production"
  }
  assert {
    condition     = aws_db_instance.this.multi_az && aws_db_instance.this.deletion_protection && aws_db_instance.this.backup_retention_period >= 14 && !aws_db_instance.this.skip_final_snapshot
    error_message = "Production needs two zones, protection and backups."
  }
  assert {
    condition     = length(aws_db_instance.replica) == 1 && aws_elasticache_replication_group.this.automatic_failover_enabled && aws_lb.this.enable_deletion_protection
    error_message = "Production needs a replica of the database and of the cache."
  }
  assert {
    condition     = contains([for variable in local.containers.web.app.environment : variable.name if variable.value != ""], "DB_REPLICA_HOST")
    error_message = "Reports must read from the replica."
  }
}

run "production_keeps_two_web_tasks" {
  variables {
    name        = "keystone-production"
    environment = "production"
  }
  assert {
    condition     = aws_appautoscaling_target.web.min_capacity == 2 && aws_appautoscaling_target.web.max_capacity == 6
    error_message = "One failing task would be an outage."
  }
}

run "only_this_repository_and_environment_can_deploy" {
  assert {
    condition     = local.deployer_subject == "repo:Backend-Aditya@143249966/keystone@1508519564:environment:staging"
    error_message = "A pull request, a fork or another environment could deploy."
  }
  assert {
    condition     = one([for c in data.aws_iam_policy_document.deployer_trust.statement[0].condition : c.values if endswith(c.variable, ":sub")]) == tolist([local.deployer_subject])
    error_message = "The role does not check who asks."
  }
  assert {
    condition     = one([for c in data.aws_iam_policy_document.deployer_trust.statement[0].condition : c.test if endswith(c.variable, ":sub")]) == "StringEquals"
    error_message = "The subject must match exactly."
  }
  assert {
    condition     = one([for c in data.aws_iam_policy_document.deployer_trust.statement[0].condition : c.values if endswith(c.variable, ":ref")]) == tolist(["refs/heads/main"])
    error_message = "Another branch could deploy with a workflow of its own."
  }
}
