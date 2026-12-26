locals {
  production = var.environment == "production"
  zones      = slice(data.aws_availability_zones.available.names, 0, 2)
}

data "aws_availability_zones" "available" {
  state = "available"
}

module "vpc" {
  source  = "terraform-aws-modules/vpc/aws"
  version = "6.9.0"

  name = var.name
  cidr = var.vpc_cidr
  azs  = local.zones

  public_subnets  = [for i in range(2) : cidrsubnet(var.vpc_cidr, 8, i)]
  private_subnets = [for i in range(2) : cidrsubnet(var.vpc_cidr, 8, 10 + i)]
  # Without a route to the internet, in either direction.
  intra_subnets = [for i in range(2) : cidrsubnet(var.vpc_cidr, 8, 20 + i)]

  # Tasks fetch their image and secrets through it.
  enable_nat_gateway     = true
  single_nat_gateway     = !local.production
  one_nat_gateway_per_az = local.production

  manage_default_security_group = true
}

# One group for each thing that listens. Tasks share a group, because they all call the same services.
resource "aws_security_group" "this" {
  for_each = {
    load-balancer = "Receives requests from CloudFront"
    tasks         = "The web server and the workers"
    database      = "PostgreSQL"
    cache         = "Valkey"
    brokers       = "Kafka"
  }

  name_prefix = "${var.name}-${each.key}-"
  description = each.value
  vpc_id      = module.vpc.vpc_id
  tags        = { Name = "${var.name}-${each.key}" }

  lifecycle {
    create_before_destroy = true
  }
}

data "aws_ec2_managed_prefix_list" "cloudfront" {
  name = "com.amazonaws.global.cloudfront.origin-facing"
}

resource "aws_vpc_security_group_ingress_rule" "this" {
  for_each = {
    cloudfront    = { to = "load-balancer", from = null, port = 80 }
    requests      = { to = "tasks", from = "load-balancer", port = 8000 }
    health        = { to = "tasks", from = "load-balancer", port = 9100 }
    test-listener = { to = "load-balancer", from = "tasks", port = 8080 }
    database      = { to = "database", from = "tasks", port = 5432 }
    cache         = { to = "cache", from = "tasks", port = 6379 }
    kafka         = { to = "brokers", from = "tasks", port = 9096 }
  }

  security_group_id            = aws_security_group.this[each.value.to].id
  referenced_security_group_id = each.value.from == null ? null : aws_security_group.this[each.value.from].id
  prefix_list_id               = each.value.from == null ? data.aws_ec2_managed_prefix_list.cloudfront.id : null
  ip_protocol                  = "tcp"
  from_port                    = each.value.port
  to_port                      = each.value.port
  description                  = each.key
}

resource "aws_vpc_security_group_egress_rule" "load_balancer" {
  for_each = toset(["8000", "9100"])

  security_group_id            = aws_security_group.this["load-balancer"].id
  referenced_security_group_id = aws_security_group.this["tasks"].id
  ip_protocol                  = "tcp"
  from_port                    = each.value
  to_port                      = each.value
}

# AWS's own services and Docker Hub have no fixed addresses.
resource "aws_vpc_security_group_egress_rule" "tasks" {
  security_group_id = aws_security_group.this["tasks"].id
  cidr_ipv4         = "0.0.0.0/0"
  ip_protocol       = "-1"
}
