# Changelog

## Unreleased

- OVHcloud DNS provider for VitoDeploy 4.x: zones, records (A, AAAA, CNAME, TXT, MX, SRV, NS, CAA, PTR).
- Requests signed with the OVH application key, application secret and consumer key; EU, CA and US regions.
- Fully qualified names from Vito are converted to OVH subdomains and back.
- Every write is followed by a zone refresh, so changes (including Let's Encrypt DNS challenges) go live right away.
- Changing the type of an existing record is refused with a clear message, as OVH does not support it.
