# OVHcloud DNS for VitoDeploy

A [VitoDeploy](https://vitodeploy.com) 4.x plugin that adds **OVHcloud** as a DNS provider. Vito can then
list your OVHcloud zones and manage their records, including the records it creates on its own:
pointing a domain at a server and the `_acme-challenge` TXT records used for wildcard Let's Encrypt certificates.

> Status: early. The tests run against a Vito 4.x checkout with a faked OVH API;
> see [Verifying on your account](#verifying-on-your-account) before relying on it in production.

## Installation

**From GitHub (recommended).** In Vito go to *Admin → Plugins*, install from the URL
`https://github.com/francescomalatesta/ovh-dns-plugin`, then enable the plugin. Updates appear in the same page.

**Manually.** Copy this repository into
`app/Vito/Plugins/Francescomalatesta/OvhDnsPlugin/` of your Vito installation (the folder name matters:
it must match the namespace), open *Admin → Plugins*, then install and enable it. Manual copies do not receive updates.

## Creating the OVHcloud credentials

The plugin uses the classic OVHcloud API credentials: an **application key**, an **application secret** and a
**consumer key**. Grant them access to the DNS zones only.

1. Open the token page of your region:
   - Europe: <https://auth.eu.ovhcloud.com/api/createToken>
   - Canada and the rest of the world: <https://auth.ca.ovhcloud.com/api/createToken>
   - OVHcloud US is a separate company with its own API (`ovh-us` region): create the keys as described in the
     OVHcloud US documentation.
2. Fill in an application name and description, pick a validity (*Unlimited* avoids having to reconnect later),
   and add exactly these rights:

   | Method | Path |
   |---|---|
   | `GET` | `/domain/zone` |
   | `GET` | `/domain/zone/*` |
   | `POST` | `/domain/zone/*` |
   | `PUT` | `/domain/zone/*` |
   | `DELETE` | `/domain/zone/*` |

   To restrict the keys to a single zone, use `/domain/zone/example.com/*` instead of `/domain/zone/*`
   (the `GET /domain/zone` right is still needed to list zones).
3. In Vito go to *Settings → DNS Providers → Connect*, choose **OVHcloud**, select the API region
   (`ovh-eu`, `ovh-ca` or `ovh-us`) and paste the three keys.

### If the connection fails

Vito shows the reason OVHcloud gave. The usual ones:

| OVHcloud says | What to check |
|---|---|
| This call has not been granted | The consumer key lacks a right: it needs `GET /domain/zone` as well as the `/domain/zone/*` rights above |
| This credential is not valid | The consumer key was never validated (open its validation link) or has expired |
| This credential does not exist | The consumer key is mistyped |
| This application key is invalid | The application key is mistyped, or the API region does not match the site the keys were created on |
| Invalid signature | The application secret is mistyped |

## How records are handled

- **Names.** Vito uses fully qualified names (`app.example.com`) while OVH stores subdomains relative to the zone
  (`app`, or an empty subdomain for the apex). The plugin converts in both directions. In the record form you
  can type `@`, a subdomain (`www`) or the full name.
- **TTL.** Vito's *Auto* TTL is sent as `0`, the zone's default TTL in OVH, and shown back as *Auto*.
- **MX.** OVH keeps the priority inside the target (`10 mx1.mail.ovh.net.`). The plugin maps it to Vito's
  priority field.
- **Host names in targets** (CNAME, MX, NS, PTR, SRV) are sent with a trailing dot so OVH does not read them as
  relative to the zone, and shown without it.
- **SPF, DKIM and DMARC** records created in the OVH control panel use dedicated OVH types; Vito shows them as TXT
  and can edit them.
- **Changing a record's type is refused.** OVH cannot change the type of an existing record. Delete the record and
  create a new one instead.
- **SOA** is managed by OVH and cannot be created or edited.
- **Zone refresh.** OVH only publishes changes after a zone refresh, so the plugin refreshes the zone after every
  create, update and delete. This is what lets Let's Encrypt see the DNS challenge in time.
- Records of types Vito does not know (TLSA, SSHFP, LOC, NAPTR, ...) are listed but cannot be edited from Vito.

## Verifying on your account

The OVH API schema leaves a few details undocumented (minimum TTL, TXT quoting, how targets without a trailing dot
are read, batch reads). `scripts/probe.php` checks them on a real zone: it creates a handful of records under a
random `_vito-probe-*` subdomain, prints what OVH stored and what the published zone file contains, then deletes
them. It needs PHP 8.1+ with curl and no other dependency, and the same keys as the plugin. The script is not part of
the archive Vito installs, so download it first:

```bash
curl -fsSLO https://raw.githubusercontent.com/francescomalatesta/ovh-dns-plugin/main/scripts/probe.php
```

```bash
OVH_ENDPOINT=ovh-eu \
OVH_APPLICATION_KEY=... OVH_APPLICATION_SECRET=... OVH_CONSUMER_KEY=... \
OVH_ZONE=example.com php probe.php
```

## Development

The plugin runs inside Vito, so its checks run in a Vito checkout pinned in `scripts/env.sh` (`VITO_REF`) and kept in
the git-ignored `.vito/`. You need PHP 8.4 with the `intl`, `zip`, `ftp` and `pdo_sqlite` extensions, Composer, git,
Python 3 and `ssh-keygen`.

```bash
scripts/setup.sh
```

```bash
scripts/test.sh
```

```bash
scripts/lint.sh
```

```bash
scripts/release-check.sh
```

- `scripts/setup.sh` clones Vito at the pinned commit, installs its dependencies, prepares the SQLite test database
  and copies the plugin in.
- `scripts/test.sh` runs the Pest tests. Every OVH call is faked, so they never touch a real account. Arguments go to
  Pest, for example `--filter=refresh`.
- `scripts/lint.sh` runs Pint with Vito's rules and PHPStan at level 8. `--fix` applies Pint's fixes to this repository.
- `scripts/release-check.sh` builds the archive GitHub serves for a release and installs, enables and boots it with
  Vito's own plugin actions.

Without PHP 8.4 on your machine, set `PHP_RUN` to a command prefix that runs PHP 8.4 in the Vito checkout, for example
a Docker image that also has `ssh-keygen` (see `scripts/env.sh`).

The signature tests use the reference vectors of the official [python-ovh](https://github.com/ovh/python-ovh) client.

To work on the plugin in a running Vito, put the repository in `app/Vito/Plugins/Francescomalatesta/OvhDnsPlugin` of
that Vito and install it from the **Discover** tab.

## Releases

Releases are automatic. Describe every change that matters to users under `## [Unreleased]` in `CHANGELOG.md`, in the
[Keep a Changelog](https://keepachangelog.com/en/1.1.0/) sections. When CI passes on `main`, the `release` workflow
picks the next version from those sections, moves the entries into a dated version section, sets the same version in
`composer.json`, commits both, then creates the tag and the GitHub release. Vito installs from that release.

| Under `[Unreleased]` | Next version from 1.0.0 on | Before 1.0.0 |
|---|---|---|
| `### Removed`, or an entry starting with `**BREAKING**` | major | minor |
| `### Added`, `### Changed` or `### Deprecated` | minor | minor |
| only `### Fixed` and/or `### Security` | patch | patch |
| nothing | no release | no release |

To force a bump, for example to publish 1.0.0, run the `release` workflow by hand from the Actions tab and choose
`major`, `minor` or `patch`. Changes to tests, scripts or docs need no changelog entry and make no release. A tag is
never moved: if the computed version already exists, the workflow stops with an error.

## License

[GNU Affero General Public License v3.0](LICENSE), the same licence as VitoDeploy.
