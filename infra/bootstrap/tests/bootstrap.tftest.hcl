mock_provider "aws" {}

run "state_and_images_are_protected" {
  assert {
    condition     = aws_s3_bucket_public_access_block.state.block_public_policy && aws_s3_bucket_public_access_block.state.restrict_public_buckets && aws_s3_bucket_versioning.state.versioning_configuration[0].status == "Enabled"
    error_message = "The state must be private, and old versions must be kept."
  }
  assert {
    condition     = aws_ecr_repository.keystone.image_tag_mutability == "IMMUTABLE"
    error_message = "A released image must never change."
  }
}
