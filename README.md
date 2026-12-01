# OVHcloud DNS for VitoDeploy

A [VitoDeploy](https://vitodeploy.com) 4.x plugin that adds **OVHcloud** as a DNS provider. Vito can then
list your OVHcloud zones and manage their records, including the records it creates on its own:
pointing a domain at a server and the `_acme-challenge` TXT records used for wildcard Let's Encrypt certificates.

> Status: early. Unit and feature tests run against a Vito 4.x checkout with a faked OVH API;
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
them. It needs PHP 8.1+ with curl and no other dependency, and the same keys as the plugin.

```bash
OVH_ENDPOINT=ovh-eu \
OVH_APPLICATION_KEY=... OVH_APPLICATION_SECRET=... OVH_CONSUMER_KEY=... \
OVH_ZONE=example.com php scripts/probe.php
```

## Development

The tests run inside a Vito checkout, because the plugin extends Vito's own classes:

```bash
git clone -b 4.x https://github.com/vitodeploy/vito.git
cd vito && composer install
mkdir -p app/Vito/Plugins/Francescomalatesta
git clone https://github.com/francescomalatesta/ovh-dns-plugin.git app/Vito/Plugins/Francescomalatesta/OvhDnsPlugin
cp .env.example .env && php artisan key:generate && touch storage/database-test.sqlite
vendor/bin/pest app/Vito/Plugins/Francescomalatesta/OvhDnsPlugin/tests
```

The signature tests use the reference vectors of the official
[python-ovh](https://github.com/ovh/python-ovh) client. CI runs Pint, PHPStan (level 8) and the tests against the
`4.x` branch of Vito.

## License

MIT. See [LICENSE](LICENSE).
