output "url" {
  value = "https://${aws_cloudfront_distribution.this.domain_name}"
}

output "deployer_role" {
  description = "The variable AWS_ROLE of the GitHub environment."
  value       = aws_iam_role.deployer.arn
}

output "secrets_of_tasks" {
  description = "The secrets that each task can read. The names, not the values."
  value       = { for name, task in local.tasks : name => toset(task.secrets) }
}
