terraform {
  required_version = "~> 1.17"

  required_providers {
    aws = {
      source  = "hashicorp/aws"
      version = "~> 6.75"
    }
  }

  # infra/terraform.sh adds the bucket.
  backend "s3" {
    key          = "production/terraform.tfstate"
    encrypt      = true
    use_lockfile = true
  }
}

variable "region" {
  type    = string
  default = "ap-south-1"
}

# Never runs: the services start with 0 tasks, and each release brings its own image. See infra/deploy.sh.
variable "image" {
  type    = string
  default = "keystone@sha256:0000000000000000000000000000000000000000000000000000000000000000"
}

variable "alarm_email" {
  type = string
}

provider "aws" {
  region = var.region

  default_tags {
    tags = { Project = "keystone", Environment = "production" }
  }
}

data "aws_ecr_repository" "keystone" {
  name = "keystone"
}

data "aws_iam_openid_connect_provider" "github" {
  url = "https://token.actions.githubusercontent.com"
}

module "keystone" {
  source = "../../modules/keystone"

  name           = "keystone-production"
  environment    = "production"
  region         = var.region
  image          = var.image
  alarm_email    = var.alarm_email
  github_subject = "repo:Backend-Aditya@143249966/keystone@1508519564"
  registry_arn   = data.aws_ecr_repository.keystone.arn
  oidc_provider  = data.aws_iam_openid_connect_provider.github.arn
}

output "url" {
  value = module.keystone.url
}

output "deployer_role" {
  value = module.keystone.deployer_role
}
