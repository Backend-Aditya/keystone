variable "name" {
  description = "Prefix of every resource."
  type        = string
}

variable "environment" {
  description = "Decides about size, redundancy and protection. Also the name of the GitHub environment that may deploy."
  type        = string

  validation {
    condition     = contains(["staging", "production"], var.environment)
    error_message = "Use staging or production."
  }
}

variable "region" {
  type    = string
  default = "ap-south-1"
}

variable "image" {
  description = "The app's image, by digest. Later releases change it without Terraform: see infra/deploy.sh."
  type        = string

  validation {
    condition     = strcontains(var.image, "@sha256:")
    error_message = "Refer to the image by digest: a tag can change."
  }
}

variable "github_subject" {
  description = "How GitHub names the repository that may deploy, in its tokens: \"sub_claim_prefix\" of gh api repos/OWNER/NAME/actions/oidc/customization/sub. Contains ids, so that nobody can take over a deleted name."
  type        = string
}

variable "registry_arn" {
  description = "The image registry. See infra/bootstrap."
  type        = string
}

variable "oidc_provider" {
  description = "GitHub's identity provider in this account. See infra/bootstrap."
  type        = string
}

variable "alarm_email" {
  description = "Receives alarms and budget warnings, after confirming a message from AWS."
  type        = string
}

variable "monthly_budget" {
  description = "Warn when the account will probably cost more than this, in US dollars."
  type        = number
  default     = 50
}

variable "vpc_cidr" {
  type    = string
  default = "10.0.0.0/16"
}
