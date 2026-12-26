resource "aws_lb" "this" {
  name                       = var.name
  internal                   = true
  subnets                    = module.vpc.private_subnets
  security_groups            = [aws_security_group.this["load-balancer"].id]
  drop_invalid_header_fields = true
  # CloudFront has already written the visitor's address last. The load balancer would add the one that CloudFront calls
  # from, which the app would take for the visitor's.
  xff_header_processing_mode = "preserve"
  enable_deletion_protection = local.production
}

# One serves, the other waits for the next release.
resource "aws_lb_target_group" "this" {
  for_each = toset(["blue", "green"])

  name        = "${var.name}-${each.key}"
  target_type = "ip"
  protocol    = "HTTP"
  port        = 8000
  vpc_id      = module.vpc.vpc_id
  # Longer than the longest request.
  deregistration_delay = 35

  health_check {
    # The port for monitoring, so that checks do not count as requests.
    port                = "9100"
    path                = "/up"
    matcher             = "200"
    interval            = 10
    timeout             = 5
    healthy_threshold   = 2
    unhealthy_threshold = 3
  }
}

resource "aws_lb_listener" "this" {
  for_each = { production = 80, test = 8080 }

  load_balancer_arn = aws_lb.this.arn
  protocol          = "HTTP"
  port              = each.value

  default_action {
    type = "fixed-response"

    fixed_response {
      content_type = "text/plain"
      status_code  = "404"
    }
  }
}

resource "aws_lb_listener_rule" "production" {
  listener_arn = aws_lb_listener.this["production"].arn
  priority     = 1

  action {
    type = "forward"

    forward {
      target_group {
        arn    = aws_lb_target_group.this["blue"].arn
        weight = 100
      }
      target_group {
        arn    = aws_lb_target_group.this["green"].arn
        weight = 0
      }
    }
  }

  condition {
    path_pattern {
      values = ["/*"]
    }
  }

  # Each release changes the weights. Without this, the next "apply" would send everyone back to an old version.
  lifecycle {
    ignore_changes = [action]
  }
}

resource "aws_lb_listener_rule" "test" {
  listener_arn = aws_lb_listener.this["test"].arn
  priority     = 1

  action {
    type = "forward"

    forward {
      target_group {
        arn    = aws_lb_target_group.this["green"].arn
        weight = 100
      }
      target_group {
        arn    = aws_lb_target_group.this["blue"].arn
        weight = 0
      }
    }
  }

  condition {
    path_pattern {
      values = ["/*"]
    }
  }

  lifecycle {
    ignore_changes = [action]
  }
}

# Lets CloudFront reach a load balancer that has no public address. This part of the way stays inside AWS's network.
resource "aws_cloudfront_vpc_origin" "this" {
  vpc_origin_endpoint_config {
    name                   = var.name
    arn                    = aws_lb.this.arn
    http_port              = 80
    https_port             = 443
    origin_protocol_policy = "http-only"

    origin_ssl_protocols {
      items    = ["TLSv1.2"]
      quantity = 1
    }
  }
}

data "aws_cloudfront_cache_policy" "this" {
  for_each = toset(["Managed-CachingDisabled", "Managed-CachingOptimized"])
  name     = each.key
}

data "aws_cloudfront_origin_request_policy" "all" {
  name = "Managed-AllViewer"
}

resource "aws_cloudfront_distribution" "this" {
  enabled         = true
  comment         = var.name
  is_ipv6_enabled = true
  http_version    = "http2and3"
  # Asia, Europe and North America.
  price_class = "PriceClass_200"

  origin {
    origin_id   = "app"
    domain_name = aws_lb.this.dns_name

    vpc_origin_config {
      vpc_origin_id       = aws_cloudfront_vpc_origin.this.id
      origin_read_timeout = 35
    }
  }

  default_cache_behavior {
    target_origin_id         = "app"
    viewer_protocol_policy   = "redirect-to-https"
    allowed_methods          = ["GET", "HEAD", "OPTIONS", "PUT", "POST", "PATCH", "DELETE"]
    cached_methods           = ["GET", "HEAD"]
    cache_policy_id          = data.aws_cloudfront_cache_policy.this["Managed-CachingDisabled"].id
    origin_request_policy_id = data.aws_cloudfront_origin_request_policy.all.id
  }

  # The names of these files change with their content.
  ordered_cache_behavior {
    path_pattern           = "/build/*"
    target_origin_id       = "app"
    viewer_protocol_policy = "redirect-to-https"
    allowed_methods        = ["GET", "HEAD"]
    cached_methods         = ["GET", "HEAD"]
    cache_policy_id        = data.aws_cloudfront_cache_policy.this["Managed-CachingOptimized"].id
    compress               = true
  }

  restrictions {
    geo_restriction {
      restriction_type = "none"
    }
  }

  viewer_certificate {
    cloudfront_default_certificate = true
  }
}
