# Contributing to BuddyNext

Thanks for helping. Bug reports, fixes and documentation improvements are welcome.

## Before you start

- Search [existing issues](https://github.com/buddynext/buddynext/issues) first.
- For a security problem, follow [SECURITY.md](SECURITY.md) instead of opening an issue.
- For a new feature, open a feature request first so the scope can be agreed before you write code.

## Set up

Requirements: PHP 8.1 or newer, Composer, Node.js and a WordPress 6.9+ site to run the plugin on.

```bash
git clone https://github.com/buddynext/buddynext.git wp-content/plugins/buddynext
cd wp-content/plugins/buddynext
composer install     # also installs the git hooks (.githooks) through the post-install script
npm install          # only needed for the end-to-end tests
```

The plugin has no build step.

## Checks

```bash
composer lint        # PHPCS (WordPress coding standards)
composer lint-fix    # PHPCBF, fixes what it can
vendor/bin/phpunit   # unit and integration tests; needs the WordPress test suite (bin/install-wp-tests.sh)
npm run test:e2e     # Playwright end-to-end tests (run npm run test:e2e:install once)
```

Run lint and the tests that cover your change before opening a pull request.

## Branches and pull requests

- Work happens on the version branch for the next release (for example `1.3.4`), not on `master`. `master` only changes through a release.
- Branch from the current version branch and open your pull request against it.
- Keep a pull request to one change, and say what it does and how you checked it.
- Follow the existing code style. Text shown to users must be translatable (text domain `buddynext`).
- A Developer Certificate of Origin sign-off is not required.

## Documentation

User and developer docs live in `docs/website/`. Update them in the same pull request when behavior changes.

## License

By contributing you agree that your work is released under GPLv2 or later, the license of this project.
