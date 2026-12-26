resource "aws_db_subnet_group" "this" {
  name       = var.name
  subnet_ids = module.vpc.intra_subnets
}

resource "aws_db_parameter_group" "this" {
  name_prefix = "${var.name}-"
  family      = "postgres17"

  parameter {
    name  = "rds.force_ssl"
    value = "1"
  }

  lifecycle {
    create_before_destroy = true
  }
}

resource "aws_db_instance" "this" {
  identifier     = var.name
  engine         = "postgres"
  engine_version = "17"
  instance_class = local.production ? "db.t4g.medium" : "db.t4g.micro"
  db_name        = "keystone"

  # "keystone_admin" creates the roles of the app: see the db:prepare command. RDS could manage
  # this password itself, but then it refuses read replicas.
  username            = "keystone_admin"
  password_wo         = ephemeral.aws_secretsmanager_secret_version.this["database-admin"].secret_string
  password_wo_version = local.secret_versions.database-admin

  storage_type          = "gp3"
  allocated_storage     = 20
  max_allocated_storage = local.production ? 200 : 40
  storage_encrypted     = true

  db_subnet_group_name   = aws_db_subnet_group.this.name
  parameter_group_name   = aws_db_parameter_group.this.name
  vpc_security_group_ids = [aws_security_group.this["database"].id]
  publicly_accessible    = false
  multi_az               = local.production

  backup_retention_period   = local.production ? 14 : 1
  copy_tags_to_snapshot     = true
  deletion_protection       = local.production
  skip_final_snapshot       = !local.production
  final_snapshot_identifier = "${var.name}-final"
  delete_automated_backups  = !local.production

  auto_minor_version_upgrade      = true
  enabled_cloudwatch_logs_exports = ["postgresql"]
  performance_insights_enabled    = local.production
}

resource "aws_db_instance" "replica" {
  count = local.production ? 1 : 0

  identifier             = "${var.name}-replica"
  replicate_source_db    = aws_db_instance.this.identifier
  instance_class         = "db.t4g.medium"
  storage_encrypted      = true
  parameter_group_name   = aws_db_parameter_group.this.name
  vpc_security_group_ids = [aws_security_group.this["database"].id]
  publicly_accessible    = false
  skip_final_snapshot    = true

  auto_minor_version_upgrade = true
}

resource "aws_elasticache_subnet_group" "this" {
  name       = var.name
  subnet_ids = module.vpc.intra_subnets
}

resource "aws_elasticache_replication_group" "this" {
  replication_group_id = var.name
  description          = "Limits, usage counters and the tenant cache"
  engine               = "valkey"
  engine_version       = "8.1"
  node_type            = local.production ? "cache.t4g.small" : "cache.t4g.micro"
  num_cache_clusters   = local.production ? 2 : 1

  automatic_failover_enabled = local.production
  multi_az_enabled           = local.production
  subnet_group_name          = aws_elasticache_subnet_group.this.name
  security_group_ids         = [aws_security_group.this["cache"].id]

  at_rest_encryption_enabled = true
  transit_encryption_enabled = true
  auth_token_wo              = ephemeral.aws_secretsmanager_secret_version.this["redis"].secret_string
  auth_token_wo_version      = local.secret_versions.redis
}

resource "aws_msk_configuration" "this" {
  name = var.name

  # Topics are created below. A misspelled name must fail instead of creating one.
  server_properties = <<-PROPERTIES
    auto.create.topics.enable=false
    default.replication.factor=2
    min.insync.replicas=1
    offsets.topic.replication.factor=2
    transaction.state.log.replication.factor=2
    transaction.state.log.min.isr=1
  PROPERTIES
}

resource "aws_msk_cluster" "this" {
  cluster_name           = var.name
  kafka_version          = "3.9.x"
  number_of_broker_nodes = 2

  broker_node_group_info {
    instance_type   = "kafka.t3.small"
    client_subnets  = module.vpc.intra_subnets
    security_groups = [aws_security_group.this["brokers"].id]

    storage_info {
      ebs_storage_info {
        volume_size = 10
      }
    }
  }

  client_authentication {
    unauthenticated = false

    sasl {
      scram = true
    }
  }

  encryption_info {
    encryption_in_transit {
      client_broker = "TLS"
      in_cluster    = true
    }
  }

  configuration_info {
    arn      = aws_msk_configuration.this.arn
    revision = aws_msk_configuration.this.latest_revision
  }
}

data "aws_iam_policy_document" "kafka_secret" {
  statement {
    actions   = ["secretsmanager:GetSecretValue"]
    resources = [aws_secretsmanager_secret.this["kafka"].arn]

    principals {
      type        = "Service"
      identifiers = ["kafka.amazonaws.com"]
    }
  }
}

resource "aws_secretsmanager_secret_policy" "kafka" {
  secret_arn = aws_secretsmanager_secret.this["kafka"].arn
  policy     = data.aws_iam_policy_document.kafka_secret.json
}

resource "aws_msk_scram_secret_association" "this" {
  cluster_arn     = aws_msk_cluster.this.arn
  secret_arn_list = [aws_secretsmanager_secret.this["kafka"].arn]

  depends_on = [aws_secretsmanager_secret_version.this, aws_secretsmanager_secret_policy.kafka]
}

resource "aws_msk_topic" "this" {
  # Events of one tenant stay in order within a partition. Rejected events wait 30 days to be replayed.
  for_each = {
    "keystone.tenant-events"     = { partitions = 6, days = 7 }
    "keystone.tenant-events.dlq" = { partitions = 1, days = 30 }
  }

  cluster_arn        = aws_msk_cluster.this.arn
  name               = each.key
  partition_count    = each.value.partitions
  replication_factor = 2
  configs            = jsonencode({ "retention.ms" = tostring(each.value.days * 24 * 60 * 60 * 1000) })
}
