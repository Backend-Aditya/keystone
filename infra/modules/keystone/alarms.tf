resource "aws_sns_topic" "alarms" {
  name = "${var.name}-alarms"
}

resource "aws_sns_topic_subscription" "email" {
  topic_arn = aws_sns_topic.alarms.arn
  protocol  = "email"
  endpoint  = var.alarm_email
}

locals {
  load_balancer = { LoadBalancer = aws_lb.this.arn_suffix }

  alarms = merge({
    errors = {
      description = "The app answers with server errors"
      namespace   = "AWS/ApplicationELB"
      metric      = "HTTPCode_Target_5XX_Count"
      dimensions  = local.load_balancer
      statistic   = "Sum"
      threshold   = 5
      minutes     = 2
    }
    slow = {
      description = "5% of the requests take longer than a second"
      namespace   = "AWS/ApplicationELB"
      metric      = "TargetResponseTime"
      dimensions  = local.load_balancer
      statistic   = "p95"
      threshold   = 1
      minutes     = 3
    }
    unreachable = {
      description = "The load balancer finds no healthy task"
      namespace   = "AWS/ApplicationELB"
      metric      = "HTTPCode_ELB_5XX_Count"
      dimensions  = local.load_balancer
      statistic   = "Sum"
      threshold   = 5
      minutes     = 2
    }
    storage = {
      description = "Less than 4 GB are left for the database"
      namespace   = "AWS/RDS"
      metric      = "FreeStorageSpace"
      dimensions  = { DBInstanceIdentifier = aws_db_instance.this.identifier }
      statistic   = "Minimum"
      comparison  = "LessThanThreshold"
      threshold   = 4 * 1024 * 1024 * 1024
      minutes     = 5
    }
    }, {
    for consumer in ["activity", "usage", "notifications", "audit"] : "lag-${consumer}" => {
      description = "The ${consumer} consumer is more than 1,000 events behind"
      namespace   = "AWS/Kafka"
      metric      = "SumOffsetLag"
      dimensions = {
        "Cluster Name"   = aws_msk_cluster.this.cluster_name
        "Consumer Group" = "keystone.${consumer}"
        Topic            = "keystone.tenant-events"
      }
      statistic = "Maximum"
      threshold = 1000
      minutes   = 10
    }
    }, {
    for worker in keys(local.workers) : "stopped-${worker}" => {
      description = "No ${worker} runs"
      namespace   = "ECS/ContainerInsights"
      metric      = "RunningTaskCount"
      dimensions  = { ClusterName = var.name, ServiceName = "${var.name}-${worker}" }
      statistic   = "Maximum"
      comparison  = "LessThanThreshold"
      threshold   = 1
      minutes     = 5
    }
  })
}

resource "aws_cloudwatch_metric_alarm" "this" {
  for_each = local.alarms

  alarm_name          = "${var.name}-${each.key}"
  alarm_description   = each.value.description
  namespace           = each.value.namespace
  metric_name         = each.value.metric
  dimensions          = each.value.dimensions
  statistic           = startswith(each.value.statistic, "p") ? null : each.value.statistic
  extended_statistic  = startswith(each.value.statistic, "p") ? each.value.statistic : null
  comparison_operator = try(each.value.comparison, "GreaterThanThreshold")
  threshold           = each.value.threshold
  period              = 60
  evaluation_periods  = each.value.minutes
  # No requests means no errors. AWS also reports nothing about a consumer that has read everything.
  treat_missing_data = "notBreaching"
  alarm_actions      = [aws_sns_topic.alarms.arn]
  ok_actions         = [aws_sns_topic.alarms.arn]
}

resource "aws_budgets_budget" "this" {
  name         = var.name
  budget_type  = "COST"
  limit_amount = tostring(var.monthly_budget)
  limit_unit   = "USD"
  time_unit    = "MONTHLY"

  dynamic "notification" {
    for_each = { ACTUAL = 50, FORECASTED = 100 }

    content {
      notification_type          = notification.key
      threshold                  = notification.value
      threshold_type             = "PERCENTAGE"
      comparison_operator        = "GREATER_THAN"
      subscriber_email_addresses = [var.alarm_email]
    }
  }
}
