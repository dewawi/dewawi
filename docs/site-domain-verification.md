# Website addresses: protection and domain verification

Status 2026-12-19. Protection against overlapping addresses is implemented; domain verification is a concept only.

## Implemented protection

- **Overlapping websites** (`DEEC_Site_Resolver::hasConflict`): an active website must not use the host, port and base path of another active website, and a website of another tenant must not use a base path inside or around it. Subpaths of the same tenant stay allowed (e.g. language websites). A site without port also answers 80 and 443.
- **The administration's own address** (`DEEC_Site_Resolver::coversAdministration`): a website is rejected when its host and port are an address of the administration and its base path covers the administration's base path or starts with one of the administration's paths (modules, default controllers, stored files, login). Paths beside them (e.g. `/web`) and other hosts stay allowed. The addresses come from two sources:
  - The optional operator file `configs/site.ini` (`[administration] url[]`, see `configs/site.sample.ini`) names them authoritatively: the public name and any other name, IP address, port or base path under which the administration is reached. It is never written by the application and is not part of release packages. An unreadable file or an invalid entry refuses every activation or address change of an active website instead of guessing (`MESSAGES_SITE_URL_ADMINISTRATION_INVALID` for the operator, `MESSAGES_SITE_URL_ADMINISTRATION_UNKNOWN` for other administrators). The preview of websites that are not active yet also needs the file ([CMS preview](cms-drafts.md#preview-security-contract-v1)).
  - The saving request's own address (Host header and base path) is checked as well, but only catches mistakes: its sender chooses the Host header, and DEWAWI never trusts `X-Forwarded-Host`, `Forwarded` or similar headers. Without `configs/site.ini` only the operator of the installation (`DEEC_SystemOperator`) may therefore activate a website or change the address of an active one; other administrators see `MESSAGES_SITE_URL_ADMINISTRATION_UNKNOWN`. Existing websites keep running and inactive websites may still be prepared.
  - Reverse proxies: DEWAWI resolves websites by the Host header it receives. A proxy that forwards the public Host is covered by the public address; a proxy that rewrites it is covered by the address DEWAWI receives (enter that one in `configs/site.ini`). Requests that never reach DEWAWI with an address cannot be taken over by a website.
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
