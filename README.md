# Siteinel for WordPress

[![Tests](https://github.com/Siteinel/siteinel-wp/actions/workflows/tests.yml/badge.svg?branch=main)](https://github.com/Siteinel/siteinel-wp/actions/workflows/tests.yml)
[![PHP Lint](https://github.com/Siteinel/siteinel-wp/actions/workflows/php-lint.yml/badge.svg?branch=main)](https://github.com/Siteinel/siteinel-wp/actions/workflows/php-lint.yml)
[![Release](https://img.shields.io/github/v/release/Siteinel/siteinel-wp)](https://github.com/Siteinel/siteinel-wp/releases)
[![License: GPL v2 or later](https://img.shields.io/badge/license-GPL--2.0--or--later-blue.svg)](LICENSE.txt)
[![Support](https://img.shields.io/badge/support-help%40siteinel.app-f57923.svg)](mailto:help@siteinel.app)
[![Support us](https://img.shields.io/badge/support_us-GitHub_Sponsors-ea4aaa.svg?logo=githubsponsors)](https://github.com/sponsors/InEngine)

Keeps AI bots away from your content, and lets people and search engines through. [Siteinel](https://siteinel.app) is multi-platform: WordPress, Laravel, InEngine and plain PHP. This is the WordPress plugin, which is in beta. [Status of every platform](https://siteinel.app/platforms)

## What it does

Every request that reaches PHP is checked before WordPress and page cache plugins answer it. A CDN or server cache can answer earlier: see [README.txt](README.txt).

- **By name.** Bots that say who they are, such as GPTBot and ClaudeBot, get 403 on the URLs you close to them.
- **By address.** Visitors from the published addresses of AI companies get a captcha, or 403 if you choose.
- **By behavior.** Agents that hide both are noticed by how they act. They get a captcha that a person can pass.

A box on the WordPress dashboard shows how many visits were checked, passed, challenged and blocked.

It works without an account, and then contacts no server. With an account the list of bots is kept up to date: see the [plans](https://siteinel.app/pricing). What is sent with an account is listed in [README.txt](README.txt) under External services.

## Install

You need WordPress 6.5 and PHP 8.4, or newer.

1. Download `siteinel.zip` from the [releases](https://github.com/Siteinel/siteinel-wp/releases).
2. In WordPress, open **Plugins → Add New → Upload Plugin**, choose the file and activate it. Protection starts at once.
3. Optional: add your site at [siteinel.app](https://siteinel.app) and enter its setup code under **Settings → Siteinel**.

**Networks of sites (multisite):** each site has its own settings and data. An account counts for one domain: every site has the protection without an account until it is connected with its own setup code.

**Your data** is in the uploads folder of the site, under `siteinel` and a random name. Deleting the plugin deletes it.

**Languages** come from [translate.wordpress.org](https://translate.wordpress.org/projects/wp-plugins/siteinel/).

Page caches, CDNs, proxies and common questions: [README.txt](README.txt).

## Support

- Help with your site or account: [help@siteinel.app](mailto:help@siteinel.app)
- A bug or an idea: [open an issue](https://github.com/Siteinel/siteinel-wp/issues). Leave out IP addresses, keys and setup codes.
- **A security problem, or a way past the protection:** please do not open an issue. [Report it privately](https://github.com/Siteinel/siteinel-wp/security/advisories/new), or write to [help@siteinel.app](mailto:help@siteinel.app) with "Security" in the subject.

## Support us

If this plugin helps you, please consider [supporting our open source work](https://github.com/sponsors/InEngine). It goes to InEngine, our open source organization.

## Contribute

Fork the repository, make a `bug/…` or `feature/…` branch from **`dev`**, not from `main`, and open a pull request into `dev`. Setup, checks and rules are in [CONTRIBUTING.md](.github/CONTRIBUTING.md).

```bash
git clone https://github.com/YOUR-NAME/siteinel-wp.git siteinel && cd siteinel
git remote add upstream https://github.com/Siteinel/siteinel-wp.git && git fetch upstream
git switch -c bug/short-name upstream/dev
composer install && composer test && composer lint && composer analyse
```

`dev` is where work comes together, and `main` is the released version. Only the maintainer merges and makes releases. Please follow the [code of conduct](.github/CODE_OF_CONDUCT.md).

## License

[GPL-2.0-or-later](LICENSE.txt). A service by [Excellent InGenuity LLC](https://excellentingenuity.com).
