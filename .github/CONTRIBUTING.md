# Contributing to Siteinel for WordPress

Thank you for helping. Every change comes in as a pull request from your own fork, as either a **bug fix** or a **feature**. Please follow the [code of conduct](CODE_OF_CONDUCT.md).

**Found a security problem, or a way past the protection?** Do not open an issue or a pull request. [Report it privately](https://github.com/Siteinel/siteinel-wp/security/advisories/new).

## Before you start

- **Bug:** look through the [issues](https://github.com/Siteinel/siteinel-wp/issues) first, and open one if it is new.
- **Feature:** open an issue and wait for an answer before you write code, so that you do not work on something we cannot take.
- **A typo or a small fix:** open the pull request right away.

## Set up

You need PHP 8.4 or newer with `json`, `mbstring`, `sodium` and `pdo_sqlite`, plus Composer and Git. The tests run without WordPress.

1. Fork the repository on GitHub, and keep **Copy the `main` branch only** unchecked: you need `dev`.
2. Get your fork and install the tools:

   ```bash
   git clone https://github.com/YOUR-NAME/siteinel-wp.git siteinel
   cd siteinel
   git remote add upstream https://github.com/Siteinel/siteinel-wp.git
   composer install
   composer test
   ```

3. To try it in a browser, clone it into `wp-content/plugins/siteinel` of a local WordPress 6.0 or newer, and activate **Siteinel** under **Plugins**. It works without an account. Use a test site: the plugin runs before WordPress, so a mistake can take a site down.

## Make a change

1. Start from the newest `dev`, never from `main`. `main` holds the released version.

   ```bash
   git fetch upstream
   git switch -c bug/short-name upstream/dev       # a bug fix
   git switch -c feature/short-name upstream/dev   # a feature
   ```

2. Keep it to one bug or one feature.
3. Add a test that fails without your change.
4. Run the checks. All three have to pass:

   ```bash
   composer test      # Pest
   composer lint      # Pint (vendor/bin/pint fixes the style)
   composer analyse   # PHPStan
   ```

## Open the pull request

Push the branch to your fork and open a pull request into **`dev`**. Fill in the template, and start the title with `fix:` for a bug or `feat:` for a feature.

- The first test run waits until the maintainer allows it.
- The tests have to pass on PHP 8.4 and 8.5, and the maintainer has to approve. Only the maintainer merges and makes releases.
- Your commits are combined into one, with you as its author. It is part of the next release.

## Where things are

| Folder | What it does |
| --- | --- |
| `gate/` | Runs before WordPress. Plain PHP only: no WordPress functions, no `mbstring` |
| `includes/`, `admin/`, `public/` | The WordPress side, in WordPress code style with tabs |
| `lib/siteinel-core/` | Generated, shared by all Siteinel platforms. Changes here would be overwritten: open an issue instead |
| `tests/` | Pest tests |

- Escape what you print, check what comes in, and check nonces and permissions on every form.
- Texts for people go through the WordPress translation functions, with the text domain `siteinel`.
- Do not change the version number.
- Never put real visitors' IP addresses, keys or setup codes in code, tests or issues. For examples use `192.0.2.1` or `2001:db8::1`.

## AI tools

You may use them. Say so in the pull request, and only send code that you understand and have tested yourself.

## License

Your contribution is licensed under [GPL-2.0-or-later](../LICENSE.txt), like the plugin.
