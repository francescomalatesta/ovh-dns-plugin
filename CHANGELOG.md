# Changelog

All notable changes to this project are documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/).

## [Unreleased]

## [0.2.1] - 2026-12-01

### Fixed

- When OVHcloud refuses the credentials, connecting the provider now shows OVHcloud's reason and what to check (missing rights, consumer key not validated, wrong region, wrong secret) instead of only "Couldn't connect to ovh"
- Keys pasted with spaces or line breaks around them are accepted

## [0.2.0] - 2026-12-01

### Changed

- The plugin is now licensed under the GNU Affero General Public License v3.0, the same licence as VitoDeploy, instead of MIT

## [0.1.0] - 2026-12-01

### Added

- OVHcloud as a DNS provider in Vito, for the EU, CA and US API regions, connected with an application key, application secret and consumer key
- Your OVHcloud zones can be added as domains in Vito, and their A, AAAA, CNAME, TXT, MX, SRV, NS, CAA and PTR records listed, created, edited and deleted
- Pointing a domain at a server and wildcard Let's Encrypt certificates work with OVHcloud zones: the records Vito creates land on the right subdomain and the zone is refreshed so they go live right away
- MX priorities, the zone's default TTL (shown as Auto) and the SPF, DKIM and DMARC records made in the OVHcloud control panel (shown as TXT) are handled
- Changing the type of an existing record is refused with a message explaining to delete it and create a new one, since OVHcloud does not allow it
