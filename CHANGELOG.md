# Changelog

## [Unreleased]

## [2.10.0] - 2026-12-31

### Added

- Signing in with a passkey alone is now suggested where it could be used. While it is off, Tools > Site Health says it is available (a recommendation, with a link to the setting) when the second step is on with passkeys among its methods, the library is there and the site has a secure domain; and the security screen tells an administrator who holds a passkey that they could turn it on. Nothing is shown where a constant, the environment or the configuration file fixes the setting, and the default does not change: it stays off.

## [2.9.0] - 2026-12-31

### Changed

- Over HTTPS, the cookie of a pending second step and the cookie of a trusted browser carry the `__Host-` prefix, as the cookie of the passkey sign-in already does: a browser takes them only when this very host set them, so a page of a sibling subdomain cannot plant one. The cookies of a site served over HTTP keep their names. Browsers that were trusted under the old name are asked for their second factor once more, then trusted again.

## [2.8.1] - 2026-12-30

### Fixed

- On a server whose socket reports IPv4 visitors as `::ffff:a.b.c.d`, those visitors are now told apart by their IPv4 address. They used to be grouped on one /64 and shared a single failure count.

## [2.8.0] - 2026-12-28

### Added

- A passkey that does not prove the person on the sign-in without a password (the key is one of the account's, the proof fails, or the account is locked out) fires `pollora/portcullis/second_factor_failed` with the account and, as a second argument, the method `passkey` (a listener that takes only the account is unaffected), as a wrong code does. Unlike a code asked after a password, nobody typed the password here: a listener must not read this event as "someone had the password" when the method is `passkey`. A journal or an alert (Hornet's) now sees these refusals. A key nobody knows names no account and fires nothing, so the event cannot be used to mark an account.

## [2.7.1] - 2026-12-28

### Added

- Signing in with a passkey alone fires `pollora/portcullis/second_factor_passed` with the account and the method `passkey`, as a second factor asked after a password does. A journal or an alert that follows the second factor (Hornet's does) now sees these sign-ins. A listener that fails does not stop the sign-in.

## [2.7.0] - 2026-12-17

### Added

- **Sign in with a passkey alone**, off by default. With it on, the login screen
  offers **Sign in with a passkey** under the form, and browsers that can suggest
  passkeys do so from the login field. No login, no password and no second factor
  are asked: a passkey that verifies the person is two factors in one gesture.
  The password keeps working. It needs the second factor on, with passkeys among
  its methods.
  - It is a setting like the others: a switch in Settings > Secure login, a
    `passwordless` key in the `two_factor` section of the configuration file, and
    `PORTCULLIS_PASSWORDLESS` as a constant or an environment variable, which wins
    and locks the switch. Turning it on asks for the same proof as turning the
    second step down.
  - `wp portcullis passwordless on|off|status`.
  - A Site Health test, and notices on the settings screen, say when it cannot
    work: the second step off, passkeys not allowed, no WebAuthn library, no
    HTTPS under a domain name, or a reverse proxy nobody listed (every visitor
    then shares one quota of challenges).
  - The account is found by the handle the passkey brings, and wrong answers are
    counted like wrong codes and by address. Plugins that refuse accounts on
    `wp_authenticate_user` still can. Only `wp-login.php`, posted to, reads the
    answer.
  - The challenge is asked for by the script of the page, not written into it,
    and an address is given 30 of them per 10 minutes at most (allowlisted
    addresses excepted). Behind a reverse proxy or a CDN, list it in
    `PORTCULLIS_TRUSTED_PROXIES`.
  - An account that keeps only its passkeys is no longer spared the second step
    on a trusted browser: its passkey signs it in by itself, and its password
    alone opens nothing.
- A passkey now remembers whether its authenticator keeps it itself (asked with
  the `credProps` extension when the passkey is created). Passkeys made before
  this are left as they are: nothing was recorded, and they are still accepted.

### Fixed

- **Lost your password?** no longer tells whether an account exists: a name or an
  address without one is sent to "check your email", as a known one is. Under
  `PORTCULLIS_GENERIC_LOGIN_ERRORS`, on by default.
- The counters of second factor codes are purged daily even when the
  brute-force protection is off.

## [2.6.1] - 2026-12-15

### Fixed

- A visitor asking for `/wp-admin/` (or `/wp-admin`) with pretty permalinks on is
  answered with the 404 again, where the request looped on itself: the redirect
  that turns the `wp-admin` alias into the admin address sent it to the very
  path being refused.

## [2.6.0] - 2026-12-15

### Added

- A passkey as the first second factor: the setup at sign-in and the account
  security screen offer **Use a passkey** next to the authenticator app. The
  challenge is issued after the password on the security screen, and to the
  pending sign-on at sign-in. Ten recovery codes come with it, shown before the
  sign-on opens a session, and the other sessions end.
- Accounts protected by passkeys alone: **Keep only my passkeys** on the
  account security screen removes the method that gives codes, keeps the
  passkeys and makes recovery codes when none is left. Such an account is
  offered its passkeys at sign-in and in the overlay of an expired session,
  as the main button, with a recovery code as the way out under it;
  removing its last passkey turns two-factor authentication off. New action
  `pollora/portcullis/second_factor_method_removed`.
- Settings > Secure login refuses to turn passkeys off while accounts sign in
  with passkeys alone, and names them: they would be left with their recovery
  codes only. When the configuration file or the environment turns passkeys
  off, or passkeys cannot work on the site, a notice names those accounts.
- A passkey can confirm a change on the account security screen, in place of
  a code: with the code field left empty, the browser asks for one. The answer
  only counts for that session and that screen, and as an attempt.

## [2.5.0] - 2026-12-14

### Added

- `Pollora\Portcullis\AccountEnumeration::isProtected()` tells other code
  whether visitors are kept from listing the accounts, so that a package which
  closes the same doors, such as pollora/hornet, can step aside.

- Passkeys, as an addition to the second factor of an account. From the
  account security screen, an account that already has a second factor can add
  passkeys, name them, and remove them; each change asks for a code, and adding
  one signs other sessions out and forgets the trusted browsers. Needs
  `web-auth/webauthn-lib` (suggested, not required) and a site served over
  HTTPS. `PORTCULLIS_PASSKEY_DOMAIN` can name a parent domain for the keys.
- The action `pollora/portcullis/second_factor_enabled` passes `passkey` when a
  passkey is added, and the owner of the account gets an email.
- Signing in with a passkey: the code screen offers the passkeys of the account
  next to the code field, which stays for browsers that cannot use them. Each
  answer counts as an attempt, like a code, and a key whose counter does not go
  up is refused. The action `pollora/portcullis/second_factor_passed` then
  passes `passkey`.
- `wp portcullis 2fa status` lists the passkeys of an account, with the domain
  each belongs to.
- Settings > Secure login has a switch for passkeys, and says when they are
  allowed but cannot work: the WebAuthn library missing, or a site not served
  over HTTPS under a domain name.

## [2.4.0] - 2026-12-10

### Added

- Groundwork for passkeys: an account's passkeys can be stored next to its other
  second factor (`Passkey`, `PasskeyStorePort`), an account with a passkey counts
  as having a second factor, and a reset removes its passkeys. No screen adds or
  uses a passkey yet: enrolment and sign-in come in a later version.

### Changed

- `passkey` is now the name of a built-in method: an added method can no longer take it.

### Security

- A session opened with the password alone now ends once its account must set a
  second factor up and can no longer put it off: when a role becomes required,
  or when the grace period of a session opened with "later" is over. Signing in
  again leads to the setup. Application passwords are not affected.
- `wp portcullis 2fa reset <user>` now ends the sessions of the account, as it
  already forgot its trusted browsers.
- Typing the password again while signed in no longer skips the second step
  unless the current session was itself opened after the second factor (or by a
  trusted browser). A session opened with the password alone, such as one from
  before an account had to set a second factor up, could otherwise be renewed
  as a fresh "Remember Me" session. Sessions opened before this version carry
  no such mark: their owner is asked for the code once more.
- Taking over the second factors of the Two Factor plugin from Settings › Secure
  login now asks who does it for their password, or their own code, as lowering
  the protection already did. `wp portcullis 2fa import` is unchanged.

## [2.3.1] - 2026-12-09

### Fixed

- Requests arriving together could send more sign-in codes by email than the limits allow (one a minute, five an hour). One request at a time now sends to an account.

## [2.3.0] - 2026-12-08

Two-factor authentication. It is off until you turn it on: updating changes
nothing about how anybody signs in.

### Added

- `Pollora\Portcullis\TwoFactor` lets other code ask whether the second factor is
  on, whether an account has set one up or must, and where it does so.
- Actions `pollora/portcullis/second_factor_passed` and
  `pollora/portcullis/second_factor_failed` report what happens at the second step
  of a sign-on.
- `wp portcullis 2fa import` takes over what was set up with the Two Factor
  plugin: authenticator keys, backup codes and codes by email.
- Settings › Secure login proposes the same on a site coming from that plugin,
  names the accounts that cannot be taken over, and says when to deactivate it.
- On a multisite, the second factor is asked of an account according to the roles
  it holds on any site, and of super administrators; the settings screen counts,
  lists and offers roles across the whole network.
- Other second factors can be added with the
  `pollora/portcullis/second_factor_methods` filter, by implementing
  `SecondFactorMethod`, then named in `methods` to be offered, like codes by
  email. An account keeps being asked for a second step when its
  method is no longer registered.
- Two-factor authentication: authenticator keys (RFC 6238), encrypted at rest,
  single-use recovery codes, and a lockout of their own after five wrong codes.
- With `PORTCULLIS_2FA` set to true, an account with a second factor is asked for
  its code on the login screen, and gets no session before it. The main password
  is refused over XML-RPC, REST and AJAX for such an account; application
  passwords keep working. Off by default.
- A three-step setup on the login screen (QR code or typed key, confirmation,
  recovery codes). `PORTCULLIS_2FA_REQUIRE_ROLES` names the roles that must have a
  second factor; `PORTCULLIS_2FA_GRACE_DAYS` (14 by default) is how long they can
  put it off, counted from their first sign-in.
- An account security screen, `wp-login.php?action=portcullis_security`, linked
  from the profile: set a second factor up (password asked), renew the recovery
  codes or turn it off (code asked).
- Emails to the account owner when the second factor is turned on or off, when a
  recovery code is used or the codes are renewed, and when too many wrong codes
  hold the account. Actions `pollora/portcullis/second_factor_*` report the same
  events, and the `pollora/portcullis/second_factor_email` filter changes or drops
  the emails.
- `wp portcullis 2fa status <user>`, `wp portcullis 2fa unlock <user>` and
  `wp portcullis 2fa reset <user>`.
- `wp portcullis unlock` also lifts a second factor lockout.
- Translations of the screens, notices and emails in French, German, Spanish,
  Italian, Japanese, Korean, Dutch, Polish, Brazilian Portuguese, Russian,
  Turkish and Simplified Chinese.
- The two-factor policy can be written in `config/pollora/portcullis.php` (or the
  `PORTCULLIS_CONFIG` constant) and in the `portcullis_two_factor` option.
  Constants and the environment win over the file, which wins over the option.
- A **Settings › Secure login** screen: the policy and where each setting comes
  from, adoption among the accounts concerned, and the state of the other
  protections.
  Lowering the protection there asks for a code, or the password.
- The same screen lists the accounts still without a second factor and emails
  them a reminder, at most once a day each.
  The font it uses, Space Grotesk (SIL Open Font License), is embedded.
- Codes by email as a second factor, off by default: allow them with
  `PORTCULLIS_2FA_METHODS`, `methods` in the file, or the settings screen. An
  account chooses them after proving a code reaches it, and can move to an app.
- Trusted browsers, off by default: with `trusted_devices_days` (or
  `PORTCULLIS_2FA_TRUSTED_DAYS`), an account can skip the code on a browser for up
  to 90 days, and take that back from its security screen.

### Changed

- Requires `ext-sodium`.

### Fixed

- WordPress keys set only as environment variables are now read when the
  brute-force protection derives its secret from them, as constants already were.
  On such a site, the attempt counters start again from zero after the update.

## [2.2.0] - 2026-11-19

### Security

- The remaining `$` anchors now carry the `D` modifier (a `$` accepts a final line
  break): hexadecimal subject keys, CIDR prefixes, the port suffix of
  `X-Forwarded-For` hops, integer settings and the `unlock` key check. A key with
  a trailing `\n` is now refused as malformed instead of failing a later check.
  Elsewhere defence in depth: the values were already trimmed.
- The login slug pattern is anchored with the `D` modifier, so `$` can no longer
  tolerate a trailing line break. Defence in depth: the slug was already trimmed
  before validation, and requests are compared for strict equality.

### Changed

- Requires PHP 8.3 or later (was 8.1), the floor of the Pollora quality harness
  the package now adopts. The test and static analysis tooling already needed 8.2.

## 2.1.0 — 2026-11-06

### Added

- Account enumeration protection, enabled by default and switched off with
  `PORTCULLIS_HIDE_ACCOUNTS=false`: `/wp/v2/users` and `/wp/v2/users/{id}` are
  removed for users who cannot `edit_posts`, `?author=<id>` answers a 404
  instead of redirecting to the author's slug, author archives of accounts
  without published posts answer a 404, the users sitemap is dropped, and
  oEmbed responses and comment classes no longer carry the slug.
- `PORTCULLIS_AUTHOR_ARCHIVES=false` answers every author archive with a 404 and
  points author links to the home page, independently of
  `PORTCULLIS_HIDE_ACCOUNTS`. Off by default, since it changes public URLs.
- `portcullis/account_listing_capability` and `portcullis/author_link` filters.
- `wp portcullis status` reports the account enumeration protection.
- Integration tests for the account enumeration adapters.

### Upgrading

The protection is on as soon as the package is updated. Two changes can reach an
existing integration:

- **Anonymous `/wp/v2/users` requests answer `rest_no_route`.** A headless front
  end that reads author data without authenticating, `_embed` included, loses it:
  set `PORTCULLIS_HIDE_ACCOUNTS=false`, or authenticate it and widen
  `portcullis/account_listing_capability`.
- **`?author=<id>`, the users sitemap and the archives of accounts without posts
  answer a 404.** Links or sitemap submissions that point to them stop resolving.

## 2.0.1 — 2026-09-15

### Fixed

- The attempts table is also installed when an administrator opens an
  administration screen, so that sites managed without WP-CLI do not wait for a
  first login attempt.
- A table that cannot be created is now reported with an administration notice
  and in `wp portcullis status`, instead of only in the PHP error log.
- A failed installation is retried every 15 minutes instead of on every login
  attempt.
- A table dropped while its version was still recorded is installed again on
  the next request, instead of failing until `wp portcullis install` is run.

## 2.0.0 — 2026-09-15

The package is renamed `pollora/portcullis` and gains brute-force protection.

### Added

- Brute-force protection, enabled by default: failed logins are counted per
  address and per account, and lock them out in two tiers (4 failures for
  20 minutes per address, the 4th lockout for 24 hours; 20 failures per account).
  Covers the login screen, XML-RPC, REST application passwords and pluggable
  `wp_authenticate()` replacements.
- Client address resolution through trusted proxies, reading `X-Forwarded-For`
  from right to left. IPv6 addresses are grouped on their /64.
- Counters stored in a dedicated table, keyed by HMAC-SHA256 of the address or
  the login, with atomic increments and conditional lockouts. Storage is
  replaceable through `AttemptStorePort`, whose behaviour is pinned by a contract
  suite.
- Generic login errors that no longer tell unknown accounts from wrong passwords.
- `wp portcullis lockouts`, `unlock`, `install` and `purge`.
- `portcullis/lockout_message` filter and `portcullis/locked_out` action.
- An integration suite running the storage contract on a real WordPress
  installation.

### Changed

- Package renamed from `pollora/hidden-login` to `pollora/portcullis`; the two
  conflict.
- Namespace `Pollora\HiddenLogin` becomes `Pollora\Portcullis`, and the
  composition root `HiddenLogin` becomes `Portcullis`.
- Configuration keys `PORTCULLIS_LOGIN_SLUG` and `PORTCULLIS_ENABLED`.
- Filters renamed `portcullis/allowed_default_actions`,
  `portcullis/public_admin_scripts` and `portcullis/render_theme_404`.
- WP-CLI command renamed `wp portcullis`.

### Deprecated

Still working, to be removed in 3.0:

- `HIDDEN_LOGIN_SLUG` and `HIDDEN_LOGIN_ENABLED`, read after the new keys.
- `hidden_login/*` filters, applied before the new ones.
- `wp hidden-login`.
- `Pollora\HiddenLogin\HiddenLogin::boot()` and the `Pollora\HiddenLogin\Port\Out`
  interfaces.

### Breaking

- `HookRegistrarPort` has a new `doAction()` method. Only custom implementations
  of the port are affected.

## 1.0.2

- Stop core's convenience redirects from disclosing the login slug.

## 1.0.1

- License the package under MIT.

## 1.0.0

- Initial release.
