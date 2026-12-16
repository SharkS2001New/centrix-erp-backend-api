# Work log — CI container registry reliability

Date: 2026-12-16
Topic: Critical tests and image build failing during Docker Hub pulls

## Findings

- The Critical workflow failed before tests started because the MySQL service
  image pull from Docker Hub returned an authentication error.
- The Docker publish workflow failed while Buildx pulled its BuildKit daemon
  image from Docker Hub, which returned HTTP 429 from the token service.
- The build's Dockerfile also pulls the PHP and Composer base images from
  Docker Hub, so changing only the BuildKit daemon image would leave later
  image pulls exposed to the same failure.
- The separate `punycode` deprecation warning was not the cause of the failed
  workflow and does not affect the container builds.

## Changes

- Critical and full-test workflows now pull MySQL 8.0 from the public Amazon
  ECR mirror of Docker Official Images.
- Docker Publish now pulls its BuildKit daemon from Google's public Docker Hub
  mirror and configures BuildKit to use that mirror for Docker Hub base-image
  requests (including PHP and Composer).
- Test commands, build inputs, image tags, and publish behavior are unchanged.

## Verification and limits

- Public manifest requests returned HTTP 200 for the configured MySQL,
  BuildKit, PHP, and Composer image tags.
- GitHub Actions run logs could not be retrieved with `gh` because this
  environment is not authenticated to GitHub. No workflow run was dispatched.
- No production resources were accessed or changed; no commit or push was
  made. Re-run the Critical tests and Docker Publish workflows after the
  workflow changes are pushed.
