<p align="center">
  <a href="https://pollora.dev">
    <img src="https://raw.githubusercontent.com/Pollora/.github/main/brand/banners/portcullis.png" width="100%" alt="Portcullis: hidden login and brute-force protection for WordPress">
  </a>
</p>

<p align="center">
  <a href="https://packagist.org/packages/pollora/portcullis"><img src="https://img.shields.io/packagist/v/pollora/portcullis" alt="Latest Stable Version"></a>
  <a href="https://packagist.org/packages/pollora/portcullis"><img src="https://img.shields.io/packagist/dt/pollora/portcullis" alt="Total Downloads"></a>
  <a href="https://github.com/Pollora/portcullis/actions/workflows/tests.yml"><img src="https://github.com/Pollora/portcullis/actions/workflows/tests.yml/badge.svg" alt="Tests"></a>
  <a href="LICENSE"><img src="https://img.shields.io/github/license/Pollora/portcullis" alt="License"></a>
</p>

Secures the WordPress login, with three independent features:

- **Hidden login** — serves the login screen from a secret URL, and answers
  `wp-login.php` and `wp-admin/` with a genuine 404.
- **Brute-force protection** — locks out addresses and accounts after repeated
  failed logins, on the login screen, XML-RPC and REST application passwords alike.
- **Account enumeration protection** — stops WordPress from publishing account
  slugs, which are the logins unless someone changed them by hand.

Unlike the usual "rename wp-login" plugins, the hidden login does not reimplement
the login screen: it includes the WordPress file itself from the secret URL. Every
authentication flow — password recovery, two-factor, single sign-on, privacy
request confirmation — therefore keeps working exactly as WordPress and your
plugins intend, at a different address.

> Formerly `pollora/hidden-login`. See [Upgrading from pollora/hidden-login](#upgrading-from-pollorahidden-login).

## Installation

```bash
composer require pollora/portcullis
```

Requires PHP 8.3 or later. Pollora is not a dependency: it runs on any Composer-managed WordPress, Bedrock included.

That is the whole installation. The package registers itself through Composer's
`autoload.files`, which on a WordPress installation runs from `wp-config.php` —
well before `add_action()` even exists. It therefore schedules its own boot on
`muplugins_loaded` through WordPress' pre-initialized hook array, the mechanism
`wp-settings.php` normalizes with `WP_Hook::build_preinitialized_hooks()`. No
must-use plugin, no service provider, no call to add anywhere.

Hosts that need control over the moment, or want to inject their own adapters,
can still call the composition root explicitly — it is idempotent, so doing both
is harmless:

```php
\Pollora\Portcullis\Portcullis::boot();
```

## Configuration

Every value is read from a PHP constant first and from the environment as a
fallback. On Bedrock, expose the ones you set as constants in
`config/application.php`:

```php
Config::define('PORTCULLIS_LOGIN_SLUG', env('PORTCULLIS_LOGIN_SLUG') ?: null);
```

**Neither the login slug, nor the throttle settings, nor any secret is stored in
the database, on purpose.** Options would travel with production dumps restored on
staging and local machines, where they would either leak production secrets or
lock developers out. The [two-factor policy](#two-factor-authentication) is the
exception: it can be saved there, and constants, the environment and the
configuration file all win over it.

### Package

```dotenv
PORTCULLIS_ENABLED=false   # optional kill switch for every feature, enabled by default
```

It defaults to enabled: an installation that pulled the package in has opted in,
so turning it off has to be deliberate. An unrecognized value counts as enabled,
because a typo must not silently drop a security control.

### Hidden login

```dotenv
PORTCULLIS_LOGIN_SLUG=acces-prive
```

The slug must be a single URL segment: lowercase letters, digits, hyphens and
underscores, at least 5 characters, not one of the paths WordPress already owns.

**No slug means no interception.** The feature stays completely dormant, and
WordPress behaves as it always did. That fail-open is deliberate: a freshly
provisioned environment or a missing `.env` entry must never lock everybody out
of an installation nobody can reach a terminal on.

### Brute-force protection

Enabled by default, with the defaults of
[Limit Login Attempts Reloaded](https://wordpress.org/plugins/limit-login-attempts-reloaded/)
plus a per-account threshold. Every key is optional:

```dotenv
PORTCULLIS_THROTTLE_ENABLED=true

# Per address
PORTCULLIS_MAX_RETRIES=4                  # failures before a lockout
PORTCULLIS_LOCKOUT_DURATION=1200          # 20 minutes
PORTCULLIS_MAX_LOCKOUTS=4                 # the 4th lockout is a long one (0 disables the long tier)
PORTCULLIS_LONG_LOCKOUT_DURATION=86400    # 24 hours
PORTCULLIS_RETRIES_VALIDITY=86400         # counters are forgotten 24 hours after the last failure

# Per account, all addresses combined
PORTCULLIS_ACCOUNT_MAX_RETRIES=20         # 0 counts per address only
PORTCULLIS_ACCOUNT_LOCKOUT_DURATION=1200

# Network
PORTCULLIS_TRUSTED_PROXIES=               # CIDR list: proxies whose X-Forwarded-For is believed
PORTCULLIS_ALLOWLIST=                     # CIDR list: addresses never locked out

# Privacy
PORTCULLIS_SECRET=                        # at least 32 bytes; derived from the WordPress keys when empty
PORTCULLIS_GENERIC_LOGIN_ERRORS=true      # stop telling unknown accounts from wrong passwords
```

The same switch covers **Lost your password?** on the login screen: a name or an
address without an account is sent to "check your email", as a known one is. Someone
who mistypes theirs gets that page too, and no message. Forms of other plugins that
reset passwords are not covered, and an account that exists still takes the time of
sending its email.

A rejected value — a threshold that is not an integer, a lockout longer than the
validity window, a malformed range — does not switch the protection off: the
defaults apply, and the error is logged and shown as an admin notice.

### Account enumeration protection

```dotenv
PORTCULLIS_HIDE_ACCOUNTS=true      # enabled by default
PORTCULLIS_AUTHOR_ARCHIVES=true    # false closes /author/<slug> and points author links home
```

The two keys are independent: a headless front end that reads `/wp/v2/users`
can keep it with `PORTCULLIS_HIDE_ACCOUNTS=false` and still close the archives.

Author archives that list posts stay public unless `PORTCULLIS_AUTHOR_ARCHIVES`
is set to a falsy value: closing them changes public URLs, so it has to be asked
for. An unrecognized value keeps them public.

### Two-factor authentication

Off by default. Needs `ext-sodium`.

```dotenv
PORTCULLIS_2FA=true
PORTCULLIS_2FA_REQUIRE_ROLES=administrator,editor   # roles that must have a second factor, none by default
PORTCULLIS_2FA_GRACE_DAYS=14                        # days they can put it off, from their first sign-in
PORTCULLIS_2FA_METHODS=totp,email,passkey           # add `email` to allow codes by email, off by default; leaving `passkey` out turns passkeys off
PORTCULLIS_2FA_TRUSTED_DAYS=0                       # days a browser can be trusted, 90 at most, 0 for never
PORTCULLIS_PASSKEY_DOMAIN=                          # parent domain passkeys belong to, the host of wp-login.php when unset
PORTCULLIS_SECRET=                                  # 32 random characters or more; derived from the WordPress keys when unset
```

Set `PORTCULLIS_SECRET` before anyone enrols. Authenticator keys are encrypted
with it; without it they are encrypted with a key derived from the WordPress keys
and salts, so **rotating those then breaks every enrolment**. The same happens
when a database is copied to an installation with other keys. Recovery codes keep
working in both cases, and `wp portcullis 2fa status <user>` says so.

#### The settings screen

**Settings › Secure login** shows the policy, where each setting comes from, how
many of the accounts concerned have a second factor, and the state of the other
protections. It saves to the database what the environment and the configuration
file leave open; the rest is shown locked.

It is reserved to administrators, to network administrators on a multisite, and
cannot be reached with an application password. Nobody can require a second
factor for their own role before having one: turn it on, set yours up, then add
the role.

A session alone does not lower the protection. Turning the second step off,
removing a required role, lengthening the grace period, allowing codes by email or
trusting browsers longer asks for a code of the
person saving, or their password when they have no second factor, under the same
limit of wrong answers as the sign-in. This covers the screen: code and plugins
that write the option are not stopped. Settings written in the environment or the
file cannot be changed from the screen at all.

**See who is missing** lists, fifty at a time, the accounts of the required roles
(the administrators while none is) that have no second factor, and where each
stands: days left, or compulsory at the next sign-in. **Send a reminder** emails
those not reminded in the last 24 hours, at most fifty per click. The email says
what to do and holds no sign-in link; it goes through the
`pollora/portcullis/second_factor_email` filter as `reminder`. An account
protected by the Two Factor plugin counts as protected.

On a multisite the requirement follows the roles an account holds on **any** site,
and super administrators count as administrators: the figures, the list and the
roles offered by the screen cover the whole network. On a network of thousands of
sites, expect that screen to be slow.

#### Where the policy is written

The settings above (not the secret) can also be written in a file. On
Pollora, `config/pollora/portcullis.php`:

```php
return [
    'two_factor' => [
        'enabled' => true,
        'require_roles' => ['administrator'],
        'grace_days' => 14,
        'methods' => ['totp', 'passkey'], // add 'email' to allow codes by email; leaving 'passkey' out turns passkeys off
        'trusted_devices_days' => 0,
        'passwordless' => false, // true lets a passkey sign in alone
    ],
];
```

Elsewhere, define the same array as `PORTCULLIS_CONFIG` before WordPress loads;
when it is defined, it replaces the application's file.

Each setting is looked up on its own, and the first place that has it wins:

1. the constant or environment variable;
2. the configuration file;
3. the `portcullis_two_factor` option in the database, network-wide on a multisite;
4. the default: off, no required role, 14 days, no codes by email,
   no trusted browser.

`PORTCULLIS_2FA=false` therefore turns the second step off whatever the other
places say. A name or a value that cannot be understood is ignored, with a log
line and a notice to administrators.

## Behavior

### Hidden login

| Request | Response |
| --- | --- |
| `/<slug>` | The native login screen, with every `action` it supports |
| `wp-login.php` | 404, for everyone |
| `/login`, `/login.php`, `/wp-login.php` at the site root | 404 — core's `wp_redirect_admin_locations()` would otherwise redirect them to the slug |
| `/admin`, `/dashboard` | Redirected to `wp-admin`, as core does — they disclose nothing |
| `wp-admin/*`, anonymous | 404, emitted **before** `auth_redirect()` could leak the slug |
| `wp-admin/*`, authenticated | Untouched |
| `wp-admin/admin-ajax.php`, `admin-post.php` | Untouched — the public site depends on them |
| WP-CLI, WP-Cron | Untouched |

The following keep working through the secret URL, because WordPress builds all
of them with `site_url()` / `network_site_url()` and the `login` scheme:

`?action=lostpassword` · `?action=rp` and `?action=resetpass` (the link in the
reset email) · `?action=logout` · `?action=register` · `?action=postpass`
(password-protected posts) · `?action=confirmaction` (privacy requests) ·
`?checkemail=confirm|registered` · `interim-login=1` (the expired-session modal)
· the `wp_new_user_notification` email.

### Brute-force protection

Failures are counted on two independent scopes:

- **per address** — every 4 failures lock the address out for 20 minutes, and
  the 4th lockout lasts 24 hours. IPv6 addresses are grouped on their /64, which
  a single subscriber can rotate through for free.
- **per account** — 20 failures on one account, from any number of addresses,
  lock that account out. This is what stops a botnet spreading its guesses across
  thousands of addresses, each staying under the per-address threshold. The
  threshold is higher so that nobody can lock a colleague out by mistyping their
  login a few times. Attempts by username and by email address count together.

While locked out, an attempt is refused **before** its password is checked: the
refusal costs one primary key lookup and no password hashing, the right password
gets the attacker nowhere, and the response carries a `429` status and a message
saying how long to wait. Refused attempts are not counted.

| Entry point | Covered by |
| --- | --- |
| Login screen, `wp_signon()` | `authenticate` filter |
| XML-RPC | `authenticate` filter |
| REST API with an application password | `determine_current_user` and `application_password_failed_authentication` |
| Pluggable `wp_authenticate()` replacements | `wp_login_failed` fallback |

A successful login clears the failures **of the account only**. Clearing the
address as well would let anyone holding an account — on a site with open
registration, anyone — reset their own address between two bursts of guesses on
someone else's account.

#### Client address

By default the TCP peer, `REMOTE_ADDR`, is the client. Behind a reverse proxy or a
CDN, list the proxies in `PORTCULLIS_TRUSTED_PROXIES`: `X-Forwarded-For` is then
read **from right to left**, past trusted proxies only, and the first address
that is not one of them is the client.

The direction matters. Proxies *append* to the header, and the client writes
whatever it wants on its left. Limit Login Attempts Reloaded reads the leftmost
valid address, which lets an attacker send a different made-up identity with
every request and never be locked out.

#### Storage

Counters live in a dedicated table, `{base_prefix}portcullis_attempts`: one
compact row per address or account, found by primary key. No command is needed
to create it:

- it is installed on the first login attempt, or as soon as an administrator
  opens any administration screen, whichever comes first;
- if it cannot be created — typically a database user without the `CREATE`
  privilege — an administration notice says so, with the database error, and the
  installation is retried every 15 minutes rather than on every request;
- if the table disappears while its version is still recorded — a partial
  restore, a table dropped by hand — it is installed again on the next request.

`wp portcullis install` does the same on demand, without waiting, which suits
deployment scripts.

Transients were ruled out: without a persistent object cache they land in
`wp_options`, two rows per key, with no index a purge could use — an attack would
bloat the one table every request reads.

Concurrency is handled by the database. Every failure is a single
`INSERT … ON DUPLICATE KEY UPDATE`, and a lockout is a conditional `UPDATE`
applied only while the threshold is still reached, so simultaneous failures can
neither lose increments nor stack lockouts. Expired counters are purged daily,
in batches, through WP-Cron.

Addresses and logins are never stored in clear: rows are keyed by an
HMAC-SHA256 under `PORTCULLIS_SECRET`. That is pseudonymization — whoever holds
the secret can still test whether an address was recorded — but the table alone
reveals nothing, and a production dump restored elsewhere blocks nobody, because
the secret differs between environments.

Any other storage — Redis, say — plugs in by implementing `AttemptStorePort`:

```php
\Pollora\Portcullis\Portcullis::boot(store: new MyRedisAttemptStore());
```

Its expected behavior is pinned down by the contract suite in `tests/Contract`,
which the MySQL adapter and the in-memory reference implementation both pass.

Storage errors fail open: the error is logged and logins keep working, rather
than a missing table locking everybody out.

#### Lockout log

Every lockout writes one line to the PHP error log — the only place the address
and the login appear in clear — in a format suitable for grepping or fail2ban:

```
[portcullis] lockout scope=ip ip=203.0.113.7 login="admin" until=2026-09-15T14:25:42Z tier=regular
```

### Account enumeration protection

WordPress derives an account's slug from its login, then publishes the slug in
several places. Each one gives away half of the credentials — the half the
hidden login and the brute-force protection assume is unknown.

| Request | Response |
| --- | --- |
| `/wp-json/wp/v2/users`, `/wp-json/wp/v2/users/{id}` | `rest_no_route`, for users who cannot `edit_posts`. The block editor's author selector keeps working |
| `/wp-json/wp/v2/users/me` | Untouched — it only ever describes the requester |
| `/wp-json/` | No longer lists the two routes above |
| `?author=<id>`, under pretty permalinks | The theme's 404, without the redirect whose `Location` spelled the slug. Without pretty permalinks it is the canonical archive URL, and follows the archive rules below |
| `wp-sitemap-users-*.xml` | No users sitemap |
| oEmbed responses | No `author_name`, no `author_url` |
| Comments by registered users | No `comment-author-<slug>` class; `byuser` and `bypostauthor` stay |
| `/author/<slug>` and its feeds, for an account without published posts | The theme's 404. Core answers them for any member — a customer included — which confirms that the account exists |
| `/author/<slug>` and its feeds, for an author with posts | Public; the theme's 404 with `PORTCULLIS_AUTHOR_ARCHIVES=false` |
| `get_author_posts_url()` | The home URL, or what `portcullis/author_link` returns, with `PORTCULLIS_AUTHOR_ARCHIVES=false` only |

The routes are removed rather than refused, so that the answer is the one an
installation without them would give. Archives are answered with a 404 where core
decides its own, on the resolved main query: REST requests filtered by author,
forms that post an `author` field and the administration's post lists by author
are left alone.

Two disclosures are out of the package's reach:

- **The display name.** WordPress fills it with the login when an account is
  created, and themes, feeds and SEO plugins print it on every post. Give each
  author a display name of their own.
- **SEO plugins' author sitemaps and archives.** Yoast SEO, for instance, has its
  own author sitemap: switch it off from the plugin's settings.

### Two-factor authentication

An account with an authenticator app (any TOTP app: Google Authenticator,
1Password, Bitwarden…) is asked for its 6-digit code after its password, and
**gets no session before it**. Ten single-use recovery codes replace a lost
phone.

An account of a required role without one is walked through the setup at sign-in:
scan a QR code, confirm with a code, keep the recovery codes. It can choose
*Later* until the grace period ends; then its sessions opened with the password
alone end, including those opened before its role was required, and the next
sign-in leads to the setup. Anyone signed in can also set it up, renew
the recovery codes or turn it off (unless their role requires it) on
`wp-login.php?action=portcullis_security`, linked from the profile.

#### Trusted browsers

Off by default. When allowed, the code screen offers not to ask again on this
browser for the number of days set (never after a recovery code). The password is
still asked. Trust ends with a new password or a new second factor, from the
account security screen, with `wp portcullis 2fa reset`, and for everyone as soon
as the setting goes back to 0; shortening it shortens the trust already given.
The browser keeps a random token in an `HttpOnly` cookie, the database only its
hash; an account holds ten at most.

With `PORTCULLIS_PASSWORDLESS` on, an account that keeps only its passkeys is
spared nothing: its passkey signs it in by itself, so no browser is offered to it
or remembered.

#### Passkeys

An account that already has a second factor can add passkeys from the account
security screen: a fingerprint, a face or a device PIN then confirms its sign-in.
Adding or removing one asks for a code; adding one signs the other sessions out,
forgets the trusted browsers and emails the owner. The person is always
verified by the authenticator, each challenge is kept on the server and answers
once, and the origin and domain of every answer are checked.

A passkey can also be the first second factor of an account: **Use a passkey**
is offered next to the authenticator app in the setup at sign-in, and on the
account security screen after the password. Ten recovery codes come with it,
for when the passkey is lost: as with an app, they are shown before the sign-on
opens a session, and the other sessions end. The account then signs in with its
passkeys alone (see below).

At sign-in, the code screen then offers a button to use one of them, next to the
code field. A passkey answer counts against the same limit as wrong codes, and
a key whose signature counter goes back (a sign that it was copied) is refused.
The button is not offered in the overlay shown when a session expires in the
admin, nor when a recovery code is asked for.

On the account security screen, a change can then be confirmed with a passkey
instead of a code: leave the code field empty and choose the change. The answer
is tied to the session and to that screen, so an answer given to sign in cannot
confirm a change, nor the reverse, and it counts against the same limit.

An account with a passkey of the site's domain can then keep only its passkeys:
**Keep only my passkeys** removes the authenticator app, the codes by email or
the method a plugin added, after the same confirmation. Its passkeys, or a
recovery code, then confirm its sign-ins, in the overlay of an expired session
too; when no recovery code is left, new ones are made and shown. Removing the
last passkey of such an account turns two-factor authentication off, which a
role that requires it refuses. The action
`pollora/portcullis/second_factor_method_removed` passes the account and what
was removed (`totp`, `email` or `added`), and the owner gets an email.

With `PORTCULLIS_PASSWORDLESS` on, such an account signs in without a password:
the passkey is enough. The password stays as the way back when the passkeys are
lost, followed by a recovery code; with both lost, an administrator runs
`wp portcullis 2fa reset`.

They need `composer require web-auth/webauthn-lib` and a site served over HTTPS
(or `localhost`); without either, nothing about them is shown. They are on when
`PORTCULLIS_2FA_METHODS` is not set; when it is, add `passkey` to it. Keys belong
to the host of `wp-login.php`, or to the parent domain named by
`PORTCULLIS_PASSKEY_DOMAIN`, so that they also work on its other subdomains.
Changing that domain later leaves the keys made before it unusable.

Unlike codes by email or an added method, passkeys withdrawn from the list are
no longer offered to anyone, not even the accounts that sign in with passkeys
alone. So the settings screen refuses to turn passkeys off while such accounts
exist, and names them. Each of them can set up an authenticator app first, or
an administrator can run `wp portcullis 2fa reset <login>`. The configuration
file and the environment are not refused: when they leave passkeys out, or when
passkeys are allowed but cannot work (the library missing, a site not served
over HTTPS), the settings screen names those accounts in a notice.

The same happens when the site moves to another domain, or
`PORTCULLIS_PASSKEY_DOMAIN` changes: the passkeys made before no longer answer.
An account of passkeys alone then reads "Your passkeys cannot be used on this
site at the moment" at sign-in, and gets in with a recovery code only, until it
sets up an authenticator app, or is reset with
`wp portcullis 2fa reset <login>`.

#### Signing in with a passkey alone

Off by default. It needs the second factor on, with passkeys among its methods.
Turn it on where the other settings are written:

- the **Allow signing in with a passkey alone** switch in Settings > Secure
  login (it asks for a code, or your password, as turning the second step
  down does);
- `'passwordless' => true` in the `two_factor` section of the configuration file;
- `PORTCULLIS_PASSWORDLESS=true`, as a constant or an environment variable,
  which wins over the other two and locks the switch;
- `wp portcullis passwordless on`, `off` or `status` from a terminal (no code
  is asked, and a constant or a file that fixes it is not overridden).

```dotenv
PORTCULLIS_PASSWORDLESS=true
```

Tools > Site Health has a test for it: it says when it is on but cannot work
(the second step off, passkeys not allowed, no WebAuthn library, no HTTPS under
a domain name) or when a reverse proxy has not been listed.

The login screen then offers **Sign in with a passkey** under the form, and
browsers that can suggest passkeys do so from the login field. No login, no
password and no second factor are asked: the passkey is two factors in one
gesture. Only passkeys the authenticator keeps itself work this way, and the
password keeps working.

The page holds no challenge: its script asks
`wp-login.php?action=portcullis_passkey_options` for one. An address is given
30 per 10 minutes at most, counted behind `PORTCULLIS_TRUSTED_PROXIES`, and the
addresses of `PORTCULLIS_ALLOWLIST` are not counted. Behind a reverse proxy or a
CDN, list it in `PORTCULLIS_TRUSTED_PROXIES` first: otherwise every visitor
shares one quota, and anyone can use it up. One challenge is waited for
per browser: with the login screen open in two tabs, the last one opened wins.

#### Adding a method

A plugin or a theme can add a second factor proven by something typed into one
field: a code by SMS, a hardware token that types one. Implement
`Pollora\Portcullis\Port\Out\SecondFactorMethod` and register it:

```php
use Pollora\Portcullis\Port\Out\SecondFactorMethod;

add_filter('pollora/portcullis/second_factor_methods', function (array $methods): array {
    $methods[] = new class implements SecondFactorMethod
    {
        public function id(): string
        {
            return 'sms';
        }

        public function label(): string
        {
            return 'Text message';
        }

        public function isAvailableFor(int $userId): bool
        {
            return get_user_meta($userId, 'phone', true) !== '';
        }

        public function prompt(int $userId, bool $again): string
        {
            // Called whenever the field is shown: keep the code already sent.
            if ($again || get_transient('sms_code_'.$userId) === false) {
                $code = (string) random_int(100000, 999999);
                set_transient('sms_code_'.$userId, wp_hash($code), 600);
                my_send_sms(get_user_meta($userId, 'phone', true), $code); // limit how often
            }

            return 'Type the code sent to your phone.';
        }

        public function canResend(): bool
        {
            return true;
        }

        public function verify(int $userId, string $answer): bool
        {
            $hash = get_transient('sms_code_'.$userId);

            // Deleting says whether this request is the one that used the code up.
            return is_string($hash) && hash_equals($hash, wp_hash($answer)) && delete_transient('sms_code_'.$userId);
        }

        public function forget(int $userId): void
        {
            delete_transient('sms_code_'.$userId);
        }
    };

    return $methods;
});
```

Registering a method does not offer it. Name it in `methods`, as codes by email
are named — from the settings screen, the configuration file or the environment:

```dotenv
PORTCULLIS_2FA_METHODS=email,passkey,sms   # leave `email` out to keep codes by email off, `passkey` out to turn passkeys off
```

Accounts that already use a method keep it when it is withdrawn from the list.
On a multisite, register it for the whole network (a must-use or
network-activated plugin): sign-on can happen on any site.

Registered methods are offered at setup next to the authenticator app, to the
accounts `isAvailableFor()` accepts. Portcullis keeps which method an account
uses, counts the wrong answers and hands out the recovery codes. Remove the code
that registers a method and its accounts are still asked for a second step: they
get in with a recovery code, or after `wp portcullis 2fa reset`.

#### Codes by email

Off by default, and **weaker than an app**: whoever reads the mailbox can sign in,
and the same mailbox usually resets the password. Allow them for people without a
smartphone. Once allowed, an account can choose them instead of an app, after
proving that a code reaches it, and can move to an app later. An account using an
app is never offered a code by email.

A code has 6 digits, works once and for 10 minutes. A new one can be asked for
after a minute, five an hour at most. Withdrawing the permission stops new
accounts from choosing email; those that already use it keep being asked, so none
falls back to its password alone. If the email cannot be sent, the account gets in
with a recovery code only. Check that the site delivers its emails before allowing
this.

Five wrong codes hold the account for 15 minutes; the fourth hold lasts a day.
These thresholds are fixed. The account owner is written to by email when the
second factor is turned on or off, when recovery codes are used or renewed, and
when the account is held. The sign-in code goes through the same
`pollora/portcullis/second_factor_email` filter, as `sign_in_code`: a filter that
returns `false` for every event stops the sign-in of the accounts using email.

Unlike the rest of the package, **this fails closed**: if the attempts cannot be
counted or a key cannot be read, nobody gets in on the password alone. The ways
back are a recovery code, `wp portcullis 2fa reset <user>`, or
`PORTCULLIS_2FA=false`.

What to know before turning it on:

- **XML-RPC, REST and AJAX** refuse the main password of an account that has a
  second factor, or whose grace period has ended. Give integrations an
  [application password](https://make.wordpress.org/core/2020/11/05/application-passwords-integration-guide/).
- **Code that calls `wp_set_auth_cookie()` itself** (single sign-on, social login,
  magic links) is not asked for a code: that provider is then responsible for the
  second factor. WooCommerce does it after registration and checkout: a new
  customer is signed in until their next sign-in with a password, which is then
  held. After a password reset, no session is opened for who owes a code.
- **Code that only checks a password** with `wp_authenticate()`, without opening a
  session (Pollora's `Auth::once()` and `Auth::validate()`, some JWT or GraphQL
  login plugins), is satisfied by the password outside XML-RPC, REST and AJAX.
  Do not grant access on that check alone.
- **Sessions already open** are not ended when two-factor authentication is
  turned on.
- **An account protected by the Two Factor plugin** is left to that plugin.
- **With a hidden login**, whoever has to type a code sees the secret address.

## Operations

WP-CLI is never intercepted — it is the way back in when the slug is lost or an
administrator is locked out:

```bash
wp portcullis url                   # prints the effective login URL
wp portcullis status                # prints what is currently enforced
wp portcullis lockouts              # lists running lockouts
wp portcullis unlock 203.0.113.7    # lifts a lockout: an address, a login or a key
wp portcullis install               # creates or upgrades the table, for deployment scripts
wp portcullis purge                 # deletes expired counters now
wp portcullis 2fa status <user>     # what the account has set up
wp portcullis 2fa unlock <user>     # lifts a hold after wrong codes
wp portcullis 2fa reset <user>      # removes the second factor, ends its sessions, tells its owner
```

`<user>` is an ID, a login or an email. `wp portcullis lockouts` lists the
accounts held after wrong codes with the `account` scope; the error log tells them
apart (`scope=second_factor user=12`).

`wp hidden-login` remains available as an alias.

## Extension points

| Hook | Type | Purpose |
| --- | --- | --- |
| `portcullis/allowed_default_actions` | filter | Actions still tolerated on `wp-login.php`, for third-party code that posts to it with a hard-coded URL. Empty by default. |
| `portcullis/public_admin_scripts` | filter | `wp-admin/` scripts that stay reachable anonymously. `admin-ajax.php` and `admin-post.php` by default. |
| `portcullis/render_theme_404` | filter | Set to `false` to answer blocked requests with a minimal document instead of the theme's 404 template. |
| `portcullis/lockout_message` | filter | Message shown to a locked-out visitor. Receives the message and the timestamp the lockout ends at. |
| `portcullis/locked_out` | action | Fires on every lockout with the `Lockout`, the `ClientIp` and the submitted login — for emails, a SIEM, a chat channel. |
| `portcullis/account_listing_capability` | filter | Capability that keeps `/wp/v2/users` reachable. `edit_posts` by default. |
| `portcullis/author_link` | filter | Where author links point once `PORTCULLIS_AUTHOR_ARCHIVES=false` closes the archives. Receives the home URL and the author ID. |
| `pollora/portcullis/second_factor_enabled` | action | A second factor was set up. Receives the user ID and its kind: `totp`, `email` or `added`. |
| `pollora/portcullis/second_factor_passed` | action | An account got through the second step. Receives the user ID and how: `totp`, `email`, `passkey`, `recovery_code` or the identifier of an added method. |
| `pollora/portcullis/second_factor_failed` | action | A code was refused at sign-in, by someone who knew the password. Receives the user ID. A passkey refused on the sign-in without a password also fires it, with `passkey` as a second argument: nobody typed the password then. |
| `pollora/portcullis/second_factor_disabled` | action | It was removed. Receives the user ID and whether an operator did it from the command line. |
| `pollora/portcullis/second_factor_recovery_code_used` | action | Receives the user ID and the number of codes left. |
| `pollora/portcullis/second_factor_recovery_codes_renewed` | action | Receives the user ID. |
| `pollora/portcullis/second_factor_locked_out` | action | Too many wrong codes. Receives the user ID, the timestamp the hold ends at and whether it is the long one. |
| `pollora/portcullis/second_factor_reminder_sent` | action | An administrator reminded an account to set one up. Receives the user ID. |
| `pollora/portcullis/second_factor_methods` | filter | Methods added to the second factor, see [Adding a method](#adding-a-method). Empty by default. |
| `pollora/portcullis/second_factor_email` | filter | The email about to be sent (`to`, `subject`, `message`), with the event name and the user ID. Return `false` to send nothing. |

Every adapter can be replaced through `Portcullis::boot()`: `SlugProviderPort`,
`FeatureTogglePort`, `HookRegistrarPort`, `ThrottleSettingsPort`,
`AttemptStorePort` and `AccountEnumerationSettingsPort`.

### Asking about the second factor

Another package or a theme can read the state of the second factor through
`Pollora\Portcullis\TwoFactor`, once WordPress has loaded:

| Method | Answers |
| --- | --- |
| `TwoFactor::isEnabled()` | whether this site asks for a second factor |
| `TwoFactor::isEnrolled($userId)` | whether the account has set one up with Portcullis |
| `TwoFactor::requiredRoles()` | the roles that must have one, none while it is off |
| `TwoFactor::isRequiredFor($userId)` | whether the policy forbids it to go without |
| `TwoFactor::setupUrl()` | the account security screen, where it sets one up |

None of them changes anything: asking does not start a grace period.

### Asking about the account enumeration protection

`Pollora\Portcullis\AccountEnumeration::isProtected()` says whether visitors are
kept from listing the accounts (the REST users routes, the users sitemap, the
author of oEmbed, the comment classes). It is false when Portcullis is not
booted, is switched off with `PORTCULLIS_ENABLED`, or the protection is with
`PORTCULLIS_HIDE_ACCOUNTS`, and it follows the settings passed to
`Portcullis::boot()`. A package that closes the same doors can ask it and step
aside, instead of reading the settings again.

## Coming from the Two Factor plugin

Nobody sets anything up again: authenticator keys and backup codes are taken over
and keep working. Set `PORTCULLIS_SECRET` first, as before anyone enrols, turn
`PORTCULLIS_2FA` on, then:

```bash
wp portcullis 2fa import --dry-run   # says who can be taken over, writes nothing
wp portcullis 2fa import
wp plugin deactivate two-factor      # from then on, portcullis asks for the codes
```

Without a terminal, **Settings › Secure login** proposes the same take-over once
the second step is on, asks for your password or your own code before doing it,
and says what to do next.

Sign in to check, then delete the plugin: that erases the keys it kept
unencrypted. Deleting it **before** importing loses them.

- Accounts that only received codes by email keep receiving them, even though
  email is off by default; their security screen invites them to switch to an app.
- Accounts with nothing but backup codes, or a method from another plugin, cannot
  be taken over. The command names them and fails: deal with them first, or they
  are left with their password alone.
- The plugin tolerates a phone clock two minutes off; portcullis tolerates thirty
  seconds.
- Roles that must have a second factor are not a setting of the plugin: set
  `require_roles` here.
- On a multisite, run it once: accounts are shared by the network.

## Hook system

The package never calls `add_action()` or `apply_filters()` itself. Hook
registration sits behind `HookRegistrarPort`, with two implementations picked at
runtime:

- `PolloraHookRegistrar` — used when `Pollora\Support\Facades\Action` and
  `Filter` are loadable **and** the facade container is set, so that hooks take
  part in the framework's own lifecycle instead of bypassing it.
- `WordPressHookRegistrar` — the plain plugin API, used everywhere else.

Pollora is not a dependency: the adapter is only autoloaded once
`PolloraHookRegistrar::isAvailable()` says so, which keeps the package installable
on a bare Bedrock site and its PHP floor at 8.3.

The single exception is `Bootstrap`, which by definition runs before either
implementation could work.

## Upgrading from pollora/hidden-login

```bash
composer remove pollora/hidden-login
composer require pollora/portcullis
```

The two packages conflict, so they cannot be installed side by side.

Nothing else is required. The 1.x names keep working and can be migrated at your
own pace:

| 1.x | 2.x |
| --- | --- |
| `HIDDEN_LOGIN_SLUG` | `PORTCULLIS_LOGIN_SLUG` — the old name is still read as a fallback |
| `HIDDEN_LOGIN_ENABLED` | `PORTCULLIS_ENABLED` — same |
| `hidden_login/*` filters | `portcullis/*` — the old names are still applied, before the new ones |
| `wp hidden-login` | `wp portcullis` — the old name is an alias |
| `Pollora\HiddenLogin\HiddenLogin::boot()` | `Pollora\Portcullis\Portcullis::boot()` — the old class forwards, with a deprecation notice |
| `Pollora\HiddenLogin\Port\Out\*Port` | `Pollora\Portcullis\Port\Out\*Port` — the old names are aliases |

Two things change on upgrade:

- **Brute-force protection is on by default.** Set
  `PORTCULLIS_THROTTLE_ENABLED=false` to keep the 1.x behavior, and set
  `PORTCULLIS_TRUSTED_PROXIES` first if the site sits behind a reverse proxy —
  otherwise every visitor shares the proxy's address.
- **`HookRegistrarPort` gained `doAction()`.** Only custom implementations of the
  port are affected.

## Architecture

Hexagonal, following the Pollora layout. The Domain and Application layers
contain no WordPress call at all, which is what makes the security-critical
decisions unit-testable without booting WordPress.

```
src/
├── Domain/              Value objects — LoginSlug, RequestPath, DefaultEndpoint, FeatureState,
│                        ClientIp, IpRange, Subject, ScopePolicy, ThrottlePolicy, Lockout…
├── Application/         Pure decisions — ResolveLoginSlug, MatchHiddenLoginRequest,
│                        GuardDefaultEndpoints, ClassifyStockAlias, RewriteLoginUrl,
│                        ResolveClientIp, DeriveSubjects, CheckLockout, RecordFailedAttempt,
│                        ClearAttempts, RemoveAccountRoutes, ConcealAuthorArchive,
│                        RemoveCommentAuthorClass, RemoveOembedAuthor
├── Port/Out/            SlugProvider, FeatureToggle, HookRegistrar, RequestContext,
│                        LoginScreenRenderer, NotFoundResponder, AttemptStore, Clock,
│                        ClientAddress, ThrottleSettings, LockoutNotifier,
│                        AccountEnumerationSettings
├── Adapter/In/          Routers, URL rewriter, admin notice, login throttle guard,
│                        generic login errors, purge scheduler, account enumeration
│                        and author archive guards, WP-CLI command
├── Adapter/Out/WordPress/  Plugin API, superglobals, wp-login.php, theme 404,
│                           environment settings, MySQL store and schema, error log
├── Adapter/Out/Pollora/    Hook registrar backed by the framework's facades
├── Bootstrap.php        Composer self-registration
└── Portcullis.php       Composition root
compat/                  pollora/hidden-login 1.x names
```

### Why two hooks

The order of `wp-settings.php` dictates the split:

- **`plugins_loaded`, priority 1** is the earliest point where
  `is_user_logged_in()` is usable (`pluggable.php` is loaded just above), and it
  is still early enough to rewrite the request environment before any plugin
  reads it. It also runs *before* `wp-admin/admin.php` reaches
  `auth_redirect()`, which would otherwise redirect anonymous visitors straight
  to the secret URL.
- **`wp_loaded`, last priority** is where the response is produced. Rendering
  needs `$wp`, `$wp_query` and `$wp_rewrite`, which only exist after
  `plugins_loaded`, and running *last* is what reproduces the native ordering:
  `wp-blog-header.php` calls `wp()` once `wp_loaded` has fully completed, and
  `wp-login.php` renders once `wp-load.php` has returned. Rendering earlier
  skips whatever registers on `wp_loaded` — on a Sage theme, Acorn would not
  have bound its `template_include` filter yet and the 404 template fatals
  instead of rendering.

### Three details that are load-bearing

- **The canonical request path has no trailing slash.** The password reset
  screen scopes its `wp-resetpass-*` cookie on the current request path, while
  the form it renders posts to the rewritten URL. A slash on one side only makes
  the cookie invisible to the POST, and the reset fails with an "expired link"
  error that is close to impossible to diagnose.
- **`wp_redirect` is filtered, not just `site_url`.** `wp-login.php` redirects to
  *relative* locations in several branches —
  `wp_safe_redirect( 'wp-login.php?checkemail=confirm' )` after a lost password
  request is the one users hit first. Left alone, the browser resolves it
  against the secret slug and lands on `/<slug>/wp-login.php`.
- **The blocked request keeps its own path.** Rendering the 404 against a decoy
  path would be simpler, but WordPress echoes the current URL into the page —
  a login link's `redirect_to`, for instance — so the decoy would show up in the
  markup and hand a scanner exactly the signal this package exists to withhold.

### Known caveat

Blocked `wp-admin/` requests are rendered with `WP_ADMIN` already defined — the
admin bootstrap sets it before WordPress is even loaded, so it cannot be undone.
`is_admin()` is therefore `true` while the theme's 404 template renders, with two
consequences:

- The admin bar is unhooked explicitly. `is_admin_bar_showing()` returns `true`
  *unconditionally* under `is_admin()` — it never reaches the `show_admin_bar`
  filter — and the bar then fatals on a `null` `get_current_screen()`, because
  the administration bootstrap is interrupted long before `set_current_screen()`
  runs. Unhooking the `default-filters.php` callbacks is the only lever that
  works.
- Plugins that skip front-end output under `is_admin()` do not contribute. With
  Yoast SEO, for instance, the `wp-admin/` 404 has a plain `<head>` where a
  front-end 404 carries the SEO meta. The page renders correctly and returns
  404, but it is not byte-identical to a front-end 404 the way the
  `wp-login.php` one is.

If a theme or plugin misbehaves in that context, opt out with
`portcullis/render_theme_404`.

## Testing

```bash
composer test          # pest (unit) + phpstan + pint --test
composer test:unit
composer phpstan
composer lint
```

The integration suite runs the storage contract against the MySQL adapter, on a
table of its own, and the account enumeration adapters, on a real WordPress
installation. It creates users, posts and a comment, so point it at a disposable
one:

```bash
PORTCULLIS_WP_LOAD=/path/to/wp-load.php vendor/bin/pest --testsuite=Integration
```

## Contributing

Contributions are welcome: see the [contributing guide](https://github.com/Pollora/.github/blob/main/CONTRIBUTING.md). Report security issues privately, as described in the [security policy](https://github.com/Pollora/.github/blob/main/SECURITY.md).

## License

Portcullis is open-source software licensed under the [MIT license](LICENSE). © [RuBee group](https://rubee.group)
