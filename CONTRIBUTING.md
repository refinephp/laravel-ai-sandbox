# Contributing

Thank you for considering a contribution to Laravel AI Sandbox.

1. Open an issue before beginning a public API, driver contract or security-relevant change.
2. Install dependencies with `composer install`.
3. Run `composer quality` before submitting a pull request.
4. Add tests for behavioral changes and never include real credentials, account identifiers or private file contents in fixtures.

## Tests that need Docker

Tests in the `docker` group start real containers. They are skipped unless `AI_SANDBOX_DOCKER_TESTS=1` is set, so the default suite passes on machines without Docker.

```bash
composer test:docker
```

Run them when you touch the Docker driver, the tar or shell helpers, or the workspace copy logic. Set `AI_SANDBOX_DOCKER_TEST_IMAGE` to run them against another image, for example `debian:stable-slim` to cover GNU tools as well as BusyBox.

## Tests that need AWS

There are none. The AgentCore driver is tested against a real `BedrockAgentCoreClient` whose HTTP handler is replaced by a queue of canned responses, so requests are still validated against the service model and nothing leaves the process. Do not add tests that call AWS.

## Releasing

The package has to exist on Packagist before the first release. That is a one-time step: sign in at [packagist.org](https://packagist.org/packages/submit) with an account that can see the repository, submit the repository URL, and confirm. Packagist then lists the `dev-main` version.

The `Release` GitHub Actions workflow publishes stable semantic-version tags from `main`. Before running it:

1. Add a matching version heading to `CHANGELOG.md`.
2. Configure the `PACKAGIST_USERNAME` and `PACKAGIST_TOKEN` repository secrets. A Packagist safe API token is sufficient.
3. Open **Actions → Release → Run workflow**, leave `main` selected, and enter a tag such as `v1.2.3`. Do not enter a branch name in the version field.

The workflow validates the package, runs the complete quality suite, creates the GitHub tag and release, requests a Packagist refresh, and verifies that the version is available.
