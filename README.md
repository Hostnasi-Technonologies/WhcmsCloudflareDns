# cloudflareDns WHMCS Registrar Module

A WHMCS registrar module that integrates Cloudflare Registrar and Cloudflare DNS APIs.

It supports core registrar actions (register, renew, lock, contacts, EPP, nameservers) and DNS management through Cloudflare zones.

## Quick Start (5 Minutes)

1. Copy [cloudflareDns.php](cloudflareDns.php) into your WHMCS path: modules/registrars/cloudflareDns.php
2. In Cloudflare, create an API token with: Registrar:Edit, Zone:Read, DNS:Edit
3. In WHMCS, go to Configuration -> System Settings -> Domain Registrars and activate cloudflareDns
4. Enter Cloudflare Account ID + API Token in module settings, then save
5. Assign cloudflareDns to your TLD(s) in Domain Pricing
6. Test with one domain action (Get Nameservers or Get DNS)

If DNS actions fail, confirm the domain exists as a Cloudflare Zone and the token has zone access.

## Features

- Register domains via Cloudflare Registrar API
- Renew domains (enables auto-renew)
- Read and update registrar lock status
- Read and update registrant contact details
- Read EPP/Auth code
- Read and update nameservers
- DNS management in WHMCS client/admin area:
  - Get DNS records
  - Save DNS records (sync mode: delete managed types, recreate submitted records)

## Requirements

- WHMCS 8.x (recommended)
- PHP 7.4+ (PHP 8.x recommended)
- cURL extension enabled in PHP
- A Cloudflare account with Registrar access
- Domain(s) must exist in your Cloudflare account
- For DNS management: domain must also be present as a Cloudflare Zone

## Cloudflare API Token Setup

Create an API token in Cloudflare with the minimum required permissions:

- Registrar:Edit
- Zone:Read
- DNS:Edit

Recommended scope:

- Account resources: include the account used by this module
- Zone resources: include all zones you will manage, or All zones

How to create:

1. Cloudflare Dashboard -> My Profile -> API Tokens
2. Click Create Token
3. Start from Edit zone DNS template (or custom token)
4. Add Registrar:Edit permission
5. Add Zone:Read and DNS:Edit permissions
6. Restrict resources to your account/zones
7. Create token and copy it securely

## Install Instructions

### 1. Place the module file

Copy [cloudflareDns.php](cloudflareDns.php) to:

- modules/registrars/cloudflareDns.php

If your WHMCS uses a custom path, place it under that installation's modules/registrars directory.

### 2. Enable module logging (recommended)

In WHMCS Admin:

1. Go to Utilities -> Logs -> Module Log
2. Click Enable Debug Logging

This is useful during initial setup and troubleshooting.

### 3. Activate the registrar module

In WHMCS Admin:

1. Go to Configuration -> System Settings -> Domain Registrars
2. Find cloudflareDns
3. Click Activate

### 4. Configure module credentials

Enter these settings in the module config form:

- Cloudflare Account ID: your 32-character Cloudflare Account ID
- Cloudflare API Token: token created above
- Test Mode (Log Only):
  - Enabled = requests are logged but no live write actions are performed
  - Disabled = live API actions are executed

Save changes.

### 5. Assign registrar to TLDs

In WHMCS Admin:

1. Go to Configuration -> System Settings -> Domain Pricing
2. Edit each TLD you want to manage
3. Set Registrar to cloudflareDns
4. Save

### 6. Validate module actions

Run quick checks in WHMCS:

1. Try Register Domain on a test domain
2. Try Renew Domain
3. Open domain -> Registrar tab -> Get EPP / Lock / Contact actions
4. Open domain -> Nameservers tab -> fetch and save nameservers
5. Open Manage DNS (client/admin) for a zone-backed domain

## How DNS Sync Works

When WHMCS saves DNS records:

1. The module resolves the domain's Cloudflare zone
2. It deletes existing managed record types: A, AAAA, CNAME, MX, TXT
3. It recreates records from the submitted WHMCS record set

Notes:

- NS, SOA, CAA, SRV and other non-managed records are left untouched
- Proxy state for A/AAAA/CNAME is preserved where possible
- TTL is set to automatic (Cloudflare ttl=1)

## Important Behavior Notes

- TransferDomain is intentionally not automated:
  - Cloudflare Registrar transfer initiation is handled in Cloudflare dashboard
  - WHMCS will return a clear informational error for transfer attempts
- RegisterDomain assumes account-level default contact already exists in Cloudflare
- Nameservers are read from the zone and written via registrar domain endpoint

## Security Notes

- API token is redacted in module logs
- Requests enforce TLS verification
- No redirect-following on API calls
- Input values are sanitized before use/logging

## Troubleshooting

### "Cloudflare Account ID and API Token are both required"

- Confirm both fields are filled in registrar module settings
- Re-save the module configuration

### "Zone for <domain> not found"

- Add the domain as a Cloudflare Zone first
- Confirm the token has Zone:Read for that zone

### "Cloudflare API returned unsuccessful response"

- Open Utilities -> Logs -> Module Log and inspect the latest action
- Check token permissions and resource scoping
- Verify domain is under the same account as Account ID

### DNS records not saving fully

- Review Module Log for per-record create/delete errors
- Ensure record values are valid format for their type
- Ensure token has DNS:Edit on the target zone

### Cannot transfer domain from WHMCS

- Expected behavior
- Initiate transfer manually in Cloudflare Dashboard -> Registrar -> Transfer Domains

## Upgrade Instructions

When updating the module:

1. Back up the current module file
2. Replace with the new [cloudflareDns.php](cloudflareDns.php)
3. Keep existing WHMCS registrar settings
4. Run a basic action test (Get Nameservers, Get DNS) after deployment

## Uninstall

1. In WHMCS, deactivate cloudflareDns under Domain Registrars
2. Remove file from modules/registrars/cloudflareDns.php
3. Revoke the Cloudflare API token if no longer needed

## File List

- [cloudflareDns.php](cloudflareDns.php)
- [README.md](README.md)

## Support

If an action fails, capture:

- Timestamp of action
- Domain name
- WHMCS Module Log entry
- HTTP/API error message returned

Then use those details for support escalation.
