# The role that GitHub Actions takes for a few minutes to release. There are no access keys.
locals {
  deployer_subject = "${var.github_subject}:environment:${var.environment}"
  account          = data.aws_caller_identity.current.account_id
  task_roles       = flatten([for task in concat([module.web], values(module.worker)) : [task.task_exec_iam_role_arn, task.tasks_iam_role_arn]])
}

data "aws_caller_identity" "current" {}

data "aws_iam_policy_document" "deployer_trust" {
  statement {
    actions = ["sts:AssumeRoleWithWebIdentity"]

    principals {
      type        = "Federated"
      identifiers = [var.oidc_provider]
    }

    condition {
      test     = "StringEquals"
      variable = "token.actions.githubusercontent.com:aud"
      values   = ["sts.amazonaws.com"]
    }

    condition {
      test     = "StringEquals"
      variable = "token.actions.githubusercontent.com:sub"
      values   = [local.deployer_subject]
    }

    # A branch can change the workflow, but not this.
    condition {
      test     = "StringEquals"
      variable = "token.actions.githubusercontent.com:ref"
      values   = ["refs/heads/main"]
    }
  }
}

data "aws_iam_policy_document" "deployer" {
  # AWS offers no narrower permission for these.
  statement {
    actions   = ["ecs:RegisterTaskDefinition", "ecs:DescribeTaskDefinition", "ecs:ListTasks", "ecr:GetAuthorizationToken", "application-autoscaling:DescribeScalableTargets"]
    resources = ["*"]
  }

  statement {
    actions = ["ecs:UpdateService", "ecs:DescribeServices", "ecs:ListServiceDeployments", "ecs:DescribeServiceDeployments", "ecs:DescribeTasks"]
    resources = [
      "arn:aws:ecs:${var.region}:${local.account}:service/${var.name}/*",
      "arn:aws:ecs:${var.region}:${local.account}:service-deployment/${var.name}/*",
      "arn:aws:ecs:${var.region}:${local.account}:task/${var.name}/*",
    ]
  }

  statement {
    actions   = ["ecs:RunTask"]
    resources = [for task in keys(local.one_off_tasks) : "arn:aws:ecs:${var.region}:${local.account}:task-definition/${var.name}-${task}:*"]
  }

  statement {
    actions   = ["iam:PassRole"]
    resources = local.task_roles

    condition {
      test     = "StringEquals"
      variable = "iam:PassedToService"
      values   = ["ecs-tasks.amazonaws.com"]
    }
  }

  statement {
    actions   = ["logs:GetLogEvents"]
    resources = [for task in keys(local.one_off_tasks) : "arn:aws:logs:${var.region}:${local.account}:log-group:/aws/ecs/${var.name}-${task}/app:log-stream:*"]
  }

  statement {
    actions   = ["ecr:DescribeImages", "ecr:BatchGetImage", "ecr:GetDownloadUrlForLayer"]
    resources = [var.registry_arn]
  }

  # Images are built once, before staging. Production can only use what staging has run.
  dynamic "statement" {
    for_each = local.production ? [] : [1]

    content {
      actions   = ["ecr:BatchCheckLayerAvailability", "ecr:InitiateLayerUpload", "ecr:UploadLayerPart", "ecr:CompleteLayerUpload", "ecr:PutImage"]
      resources = [var.registry_arn]
    }
  }
}

resource "aws_iam_role" "deployer" {
  name                 = "${var.name}-deployer"
  description          = "Releases ${var.name} from GitHub Actions"
  assume_role_policy   = data.aws_iam_policy_document.deployer_trust.json
  max_session_duration = 7200
}

resource "aws_iam_role_policy" "deployer" {
  name   = "deploy"
  role   = aws_iam_role.deployer.id
  policy = data.aws_iam_policy_document.deployer.json
}
