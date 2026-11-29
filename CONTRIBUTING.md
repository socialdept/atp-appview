# Contributing

Contributions are **welcome** and will be fully **credited**.

## Etiquette

This project is open source, and as such, the maintainers give their free time to build and maintain the source code held within. They make the code freely available in the hope that it will be of use to other developers. It would be extremely unfair for them to suffer abuse or anger for their hard work.

Please be considerate towards maintainers when raising issues or presenting pull requests. Let's show the world that developers are civilized and selfless people.

It's the duty of the maintainer to ensure that all submissions to the project are of sufficient quality to benefit the project. Many developers have different skillsets, strengths, and weaknesses. Respect the maintainer's decision, and do not be upset or abusive if your submission is not used.

## Viability

When requesting or submitting new features, first consider whether it might be useful to others. Open source projects are used by many developers, who may have entirely different needs to your own. Think about whether or not your feature is likely to be used by other users of the project.

## Procedure

### Before Filing an Issue

- Search existing issues to avoid duplicates
- Check the [documentation](docs/introduction.md) to ensure it's not a usage question
- Provide a clear title and description
- Include steps to reproduce the issue
- Specify your environment (PHP version, Laravel version, package version)
- Include relevant code samples and full error messages

### Before Submitting a Pull Request

- **Discuss non-trivial changes first** by opening an issue
- **Fork the repository** and create a feature branch from `main`
- **Follow all requirements** listed below
- **Write tests** for your changes
- **Update documentation** if behavior changes
- **Run code style checks** with `vendor/bin/php-cs-fixer fix`
- **Ensure all tests pass** with `vendor/bin/phpunit`
- **Write clear commit messages** that explain what and why

## Requirements

- **[PSR-12 Coding Standard](https://www.php-fig.org/psr/psr-12/)** - Run `vendor/bin/php-cs-fixer fix` to automatically fix code style issues.
- **Add tests** - Your patch won't be accepted if it doesn't have tests. All tests must use [PHPUnit](https://phpunit.de/).
- **Document any change in behavior** - Make sure the `README.md` and any other relevant documentation are kept up-to-date.
- **Consider our release cycle** - We follow [SemVer v2.0.0](https://semver.org/). Randomly breaking public APIs is not an option.
- **One pull request per feature** - If you want to do more than one thing, send multiple pull requests.
- **Send coherent history** - Make sure each individual commit in your pull request is meaningful. If you had to make multiple intermediate commits while developing, please [squash them](https://www.git-scm.com/book/en/v2/Git-Tools-Rewriting-History#Changing-Multiple-Commit-Messages) before submitting.

## How Changes Land

`main` is protected. Every change arrives by pull request; direct pushes are
blocked.

- **Merges are squash-only, and the PR title becomes the permanent commit
  message on `main`.** Write it as one descriptive line. Individual commit
  messages are preserved in the body.
- **Both checks must pass** — `Tests (PHP 8.4 - Laravel 13)` and `php-cs-fixer`
  — and your branch must be up to date with `main` before merging.
- No approval is required, but review threads must be resolved.

## Running Tests

```bash
vendor/bin/phpunit --exclude-group integration
```

The suite runs on in-memory SQLite. CI also runs it on MySQL. To do that
locally, name the connection in the environment. Use a database of its own,
since the tests drop every table in it:

```bash
DB_CONNECTION=mysql DB_DATABASE=testing DB_USERNAME=root vendor/bin/phpunit --exclude-group integration
```

The `integration` group reaches the GitHub API to check the vendored lexicons
against upstream. It is excluded in CI and run deliberately:

```bash
vendor/bin/phpunit --group integration
```

A failure there is not a bug in this package — it means upstream moved and the
lexicons need re-pinning.

The group also runs the hosting feature against the reference PDS in Docker. It
needs a PLC directory the container can reach, and is skipped without one:

```bash
ATP_APPVIEW_HOSTING_TEST_PLC_URL=http://host.docker.internal:7100 vendor/bin/phpunit --group integration
```

## Vendored Lexicons

`lexicons/` holds the `com.atproto.space.*` and `com.atproto.simplespace.*`
definitions byte-for-byte from upstream, pinned by `lexicons/MANIFEST.json`.
**Do not edit them by hand.** Re-vendor from the pinned repository and update the
manifest in the same pull request.

## Code Style

This package follows the PSR-12 coding standard. Run PHP CS Fixer before submitting:

```bash
vendor/bin/php-cs-fixer fix
```
