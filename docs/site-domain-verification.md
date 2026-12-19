# Website addresses: protection and domain verification

Status 2026-12-19. Protection against overlapping addresses is implemented; domain verification is a concept only.

## Implemented protection

- **Overlapping websites** (`DEEC_Site_Resolver::hasConflict`): an active website must not use the host, port and base path of another active website, and a website of another tenant must not use a base path inside or around it. Subpaths of the same tenant stay allowed (e.g. language websites). A site without port also answers 80 and 443.
- **The administration's own address** (`DEEC_Site_Resolver::coversAdministration`): DEWAWI has no configured ERP address. The save request itself proves one: it was not resolved as a website and was answered by the administration for a signed-in administrator. A website at that host and port is rejected when its base path covers the administration's base path or starts with one of the administration's paths (modules, default controllers, stored files, login). Paths beside them (e.g. `/web`) and other hosts stay allowed. Behind a reverse proxy that rewrites the Host header, the check sees the internal host and cannot protect the public one; nothing is assumed in that case.
- **Concurrent saves**: saving an address or activation of an active website holds the named lock `dewawi_site_address` (10 s) from the checks until commit, so two administrators cannot both activate overlapping addresses. A save that cannot get the lock reports that it can be retried; a failed save releases the lock when its database connection ends.

## Domain verification (concept, not implemented)

Today only administrators with the website administration right assign addresses, and every address is checked against all active websites of all tenants. That is sufficient for operator-managed installations and existing domains. Verification is needed once SaaS customers assign domains themselves, because the first tenant to activate a domain would otherwise block its real owner.

Proposal, kept deliberately small:

1. **Who needs it**: only domains entered by tenants with a future SaaS self-service right. Operator-managed websites and websites that are active today are treated as verified; nothing is deactivated or re-approved by an upgrade.
2. **Proof**: one DNS TXT record `_dewawi.<host>` with a random token shown in the website administration (no file upload, no e-mail). The token is per website and host, stored server-side, and replaced when the host changes.
3. **Check**: a button "Prüfen" and the go-live check run one DNS lookup with a short timeout (`dns_get_record`, TXT only, no redirects or HTTP fetches). A domain counts as verified only after a successful lookup; a failed lookup changes nothing and says what to add.
4. **Effect**: an unverified self-service domain can be saved and prepared but not activated. Once verified, the existing conflict rules apply unchanged. Losing the TXT record later does not switch a running website off; the go-live check shows it.
5. **Data**: two nullable columns on `shop` (verification token, verified host and time) through an M1 migration of the 1.2.0 transition, plus structure.sql. No new table.

Open decisions before implementation: the SaaS self-service right and who may grant it; whether operator-managed hosts (e.g. a shared platform domain with tenant subpaths) need an allow-list instead of verification. No DNS changes, external domain takeovers or productive verification runs were made.
