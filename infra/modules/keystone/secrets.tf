# The values are made here, once, and written directly to Secrets Manager. Ephemeral values and "_wo" arguments never
# enter the plan or the state. To replace one, raise its version. Never replace audit-key: old entries would stop verifying.
locals {
  secret_versions = {
    app-key        = 1
    passport       = 1
    audit-key      = 1
    database-admin = 1
    database-app   = 1
    database-owner = 1
    database-relay = 1
    redis          = 1
    kafka          = 1
  }
}

ephemeral "random_password" "this" {
  for_each = local.secret_versions

  # Letters and digits only, because PgBouncer and Kafka read some of these from quoted settings.
  length  = 32
  special = false
}

ephemeral "tls_private_key" "passport" {
  algorithm = "RSA"
  rsa_bits  = 4096
}

# Kafka accepts only secrets with a key of the account's own.
resource "aws_kms_key" "secrets" {
  description             = "Secrets of ${var.name}"
  enable_key_rotation     = true
  deletion_window_in_days = local.production ? 30 : 7
}

resource "aws_secretsmanager_secret" "this" {
  for_each = local.secret_versions

  # Kafka requires this prefix.
  name                    = each.key == "kafka" ? "AmazonMSK_${var.name}" : "${var.name}/${each.key}"
  kms_key_id              = aws_kms_key.secrets.arn
  recovery_window_in_days = local.production ? 30 : 0
}

resource "aws_secretsmanager_secret_version" "this" {
  for_each = local.secret_versions

  secret_id = aws_secretsmanager_secret.this[each.key].id
  secret_string_wo = {
    app-key = "base64:${base64encode(ephemeral.random_password.this["app-key"].result)}"
    passport = jsonencode({
      private = ephemeral.tls_private_key.passport.private_key_pem
      public  = ephemeral.tls_private_key.passport.public_key_pem
    })
    audit-key      = ephemeral.random_password.this["audit-key"].result
    database-admin = ephemeral.random_password.this["database-admin"].result
    database-app   = ephemeral.random_password.this["database-app"].result
    database-owner = ephemeral.random_password.this["database-owner"].result
    database-relay = ephemeral.random_password.this["database-relay"].result
    redis          = ephemeral.random_password.this["redis"].result
    kafka          = jsonencode({ username = "keystone", password = ephemeral.random_password.this["kafka"].result })
  }[each.key]
  secret_string_wo_version = each.value
}

# Read back instead of reused: if creating the service fails, the next run would make up another password.
ephemeral "aws_secretsmanager_secret_version" "this" {
  for_each  = toset(["database-admin", "redis"])
  secret_id = aws_secretsmanager_secret_version.this[each.key].secret_id
}
