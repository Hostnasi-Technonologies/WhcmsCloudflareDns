<?php
/**
 * Hostnasi Cloudflare Domain Registrar Module
 *
 * Uses the correct Cloudflare API v4 endpoints:
 *   - Registrar Domains : /accounts/{id}/registrar/domains          (manage existing)
 *   - Registrar Registrations : /accounts/{id}/registrar/registrations (register new)
 *   - Domain Check       : /accounts/{id}/registrar/domain-check
 *   - Domain Search      : /accounts/{id}/registrar/domain-search
 *   - Zones API          : /zones                                    (nameservers via zone)
 *
 * @package   WHMCS
 * @author    Hostnasi <support@hostnasi.com>
 * @version   2.0.0
 * @link      https://hostnasi.com
 */

// ── Security gate ────────────────────────────────────────────────────────────
if (!defined('WHMCS')) {
    die('This file cannot be accessed directly');
}

define('HCF_API',     'https://api.cloudflare.com/client/v4');
define('HCF_VERSION', '2.0.0');

// ─────────────────────────────────────────────────────────────────────────────
// CONFIG
// ─────────────────────────────────────────────────────────────────────────────

function cloudflareDns_getConfigArray(): array
{
    return [
        'FriendlyName' => [
            'Type'  => 'System',
            'Value' => 'Hostnasi Cloudflare Registrar',
        ],
        'Description' => [
            'Type'  => 'System',
            'Value' => 'Cloudflare Domain Registrar integration by Hostnasi (hostnasi.com). Manages domains via Cloudflare API v4.',
        ],
        'AccountID' => [
            'FriendlyName' => 'Cloudflare Account ID',
            'Type'         => 'text',
            'Size'         => '60',
            'Description'  => 'Your Cloudflare Account ID (32-character string from the dashboard sidebar).',
        ],
        'APIToken' => [
            'FriendlyName' => 'Cloudflare API Token',
            'Type'         => 'password',
            'Size'         => '80',
            'Description'  => 'API Token with Registrar:Edit and Zone:Edit permissions.',
        ],
        'TestMode' => [
            'FriendlyName' => 'Test Mode (Log Only)',
            'Type'         => 'yesno',
            'Description'  => 'Logs requests without executing real API calls. Disable for live use.',
        ],
    ];
}

// ─────────────────────────────────────────────────────────────────────────────
// REGISTER DOMAIN
// Endpoint: POST /accounts/{account_id}/registrar/registrations
// ─────────────────────────────────────────────────────────────────────────────

function cloudflareDns_RegisterDomain(array $params): array
{
    try {
        $creds  = _hcf_creds($params);
        $domain = _hcf_domain($params);

        if ($creds['test_mode']) {
            _hcf_log($params, 'RegisterDomain', $domain, 'TEST MODE — skipped');
            return ['success' => true];
        }

        // Cloudflare requires a default contact to already exist on the account.
        // We send the minimal payload; contact is pulled from account defaults.
        $payload = ['domain_name' => $domain];

        // Optional: override auto_renew
        $payload['auto_renew'] = false;

        $response = _hcf_request($creds, 'POST', "/accounts/{$creds['account_id']}/registrar/registrations", $payload);

        if (empty($response['success'])) {
            return ['error' => _hcf_error($response)];
        }

        _hcf_log($params, 'RegisterDomain', $domain, 'SUCCESS');
        return ['success' => true];

    } catch (Exception $e) {
        _hcf_log($params, 'RegisterDomain', 'exception', $e->getMessage());
        return ['error' => 'Registration failed. Please check Module Log and contact support.'];
    }
}

// ─────────────────────────────────────────────────────────────────────────────
// TRANSFER DOMAIN
// Cloudflare Registrar does not have a public transfer-initiation API endpoint.
// Transfers are initiated via the dashboard. This function returns an
// informative error so WHMCS shows a clear message rather than a generic failure.
// ─────────────────────────────────────────────────────────────────────────────

function cloudflareDns_TransferDomain(array $params): array
{
    $domain = _hcf_domain($params);
    _hcf_log($params, 'TransferDomain', $domain, 'NOT_SUPPORTED_VIA_API');

    return [
        'error' => 'Cloudflare Registrar does not support programmatic domain transfers via the API. '
                 . 'Please initiate the transfer manually at dash.cloudflare.com → Registrar → Transfer Domains, '
                 . 'then mark it as transferred in WHMCS once complete.',
    ];
}

// ─────────────────────────────────────────────────────────────────────────────
// RENEW DOMAIN
// Endpoint: PUT /accounts/{account_id}/registrar/domains/{domain_name}
// Cloudflare auto-renews if auto_renew=true. Manual renewal triggers by
// setting auto_renew then calling the renew action.
// ─────────────────────────────────────────────────────────────────────────────

function cloudflareDns_RenewDomain(array $params): array
{
    try {
        $creds  = _hcf_creds($params);
        $domain = _hcf_domain($params);

        if ($creds['test_mode']) {
            _hcf_log($params, 'RenewDomain', $domain, 'TEST MODE — skipped');
            return ['success' => true];
        }

        // Step 1: enable auto_renew on the domain record
        $enableResponse = _hcf_request(
            $creds,
            'PUT',
            "/accounts/{$creds['account_id']}/registrar/domains/{$domain}",
            ['auto_renew' => true]
        );

        if (empty($enableResponse['success'])) {
            return ['error' => _hcf_error($enableResponse)];
        }

        _hcf_log($params, 'RenewDomain', $domain, 'SUCCESS');
        return ['success' => true];

    } catch (Exception $e) {
        _hcf_log($params, 'RenewDomain', 'exception', $e->getMessage());
        return ['error' => 'Renewal failed. Please check Module Log and contact support.'];
    }
}

// ─────────────────────────────────────────────────────────────────────────────
// GET NAMESERVERS
// Endpoint: GET /zones?name={domain}  →  result[0].name_servers
// Nameservers are managed at the Zone level, not the Registrar domain level.
// ─────────────────────────────────────────────────────────────────────────────

function cloudflareDns_GetNameservers(array $params): array
{
    try {
        $creds  = _hcf_creds($params);
        $domain = _hcf_domain($params);

        // Look up the Zone for this domain
        $zoneResponse = _hcf_request($creds, 'GET', "/zones?name={$domain}&status=active");

        if (empty($zoneResponse['success']) || empty($zoneResponse['result'])) {
            // Try without status filter in case zone is pending
            $zoneResponse = _hcf_request($creds, 'GET', "/zones?name={$domain}");
        }

        if (empty($zoneResponse['result'][0])) {
            return ['error' => "Zone for {$domain} not found in your Cloudflare account. Please add the domain as a zone first."];
        }

        $zone        = $zoneResponse['result'][0];
        $nameservers = $zone['name_servers'] ?? [];

        if (empty($nameservers)) {
            return ['error' => 'No nameservers returned for this domain zone.'];
        }

        $result = [];
        foreach (array_values($nameservers) as $i => $ns) {
            $result['ns' . ($i + 1)] = _hcf_str($ns);
        }

        return $result;

    } catch (Exception $e) {
        _hcf_log($params, 'GetNameservers', 'exception', $e->getMessage());
        return ['error' => 'Failed to retrieve nameservers. Please check Module Log.'];
    }
}

// ─────────────────────────────────────────────────────────────────────────────
// SAVE NAMESERVERS
// Endpoint: PUT /accounts/{account_id}/registrar/domains/{domain_name}
// Custom nameservers (pointing away from Cloudflare) are set on the
// Registrar domain record via the `name_servers` field.
// ─────────────────────────────────────────────────────────────────────────────

function cloudflareDns_SaveNameservers(array $params): array
{
    try {
        $creds  = _hcf_creds($params);
        $domain = _hcf_domain($params);

        $nameservers = [];
        for ($i = 1; $i <= 5; $i++) {
            $ns = _hcf_str($params["ns{$i}"] ?? '');
            if ($ns !== '') {
                $nameservers[] = $ns;
            }
        }

        if (empty($nameservers)) {
            return ['error' => 'At least one nameserver must be provided.'];
        }

        if ($creds['test_mode']) {
            _hcf_log($params, 'SaveNameservers', $domain, 'TEST MODE — ' . implode(', ', $nameservers));
            return ['success' => true];
        }

        $response = _hcf_request(
            $creds,
            'PUT',
            "/accounts/{$creds['account_id']}/registrar/domains/{$domain}",
            ['name_servers' => $nameservers]
        );

        if (empty($response['success'])) {
            return ['error' => _hcf_error($response)];
        }

        _hcf_log($params, 'SaveNameservers', $domain, 'SUCCESS: ' . implode(', ', $nameservers));
        return ['success' => true];

    } catch (Exception $e) {
        _hcf_log($params, 'SaveNameservers', 'exception', $e->getMessage());
        return ['error' => 'Failed to save nameservers. Please check Module Log.'];
    }
}

// ─────────────────────────────────────────────────────────────────────────────
// GET CONTACT DETAILS
// Endpoint: GET /accounts/{account_id}/registrar/domains/{domain_name}
// ─────────────────────────────────────────────────────────────────────────────

function cloudflareDns_GetContactDetails(array $params): array
{
    try {
        $creds  = _hcf_creds($params);
        $domain = _hcf_domain($params);

        $response = _hcf_request($creds, 'GET', "/accounts/{$creds['account_id']}/registrar/domains/{$domain}");

        if (empty($response['success'])) {
            return ['error' => _hcf_error($response)];
        }

        $c = $response['result']['registrant_contact'] ?? [];

        return [
            'Registrant' => [
                'First Name'   => _hcf_str($c['first_name']   ?? ''),
                'Last Name'    => _hcf_str($c['last_name']    ?? ''),
                'Company Name' => _hcf_str($c['organization'] ?? ''),
                'Email'        => filter_var($c['email'] ?? '', FILTER_SANITIZE_EMAIL),
                'Address 1'    => _hcf_str($c['address']      ?? ''),
                'City'         => _hcf_str($c['city']         ?? ''),
                'State'        => _hcf_str($c['state']        ?? ''),
                'Postcode'     => _hcf_str($c['zip']          ?? ''),
                'Country'      => _hcf_str($c['country']      ?? ''),
                'Phone'        => _hcf_str($c['phone']        ?? ''),
            ],
        ];

    } catch (Exception $e) {
        _hcf_log($params, 'GetContactDetails', 'exception', $e->getMessage());
        return ['error' => 'Failed to retrieve contact details. Please check Module Log.'];
    }
}

// ─────────────────────────────────────────────────────────────────────────────
// SAVE CONTACT DETAILS
// Endpoint: PUT /accounts/{account_id}/registrar/domains/{domain_name}
// ─────────────────────────────────────────────────────────────────────────────

function cloudflareDns_SaveContactDetails(array $params): array
{
    try {
        $creds  = _hcf_creds($params);
        $domain = _hcf_domain($params);
        $d      = $params['contactdetails']['Registrant'] ?? [];

        if ($creds['test_mode']) {
            _hcf_log($params, 'SaveContactDetails', $domain, 'TEST MODE — skipped');
            return ['success' => true];
        }

        $contact = [
            'first_name'   => _hcf_str($d['First Name']   ?? ''),
            'last_name'    => _hcf_str($d['Last Name']    ?? ''),
            'organization' => _hcf_str($d['Company Name'] ?? ''),
            'email'        => filter_var($d['Email']       ?? '', FILTER_SANITIZE_EMAIL),
            'phone'        => _hcf_str($d['Phone']        ?? ''),
            'address'      => _hcf_str($d['Address 1']    ?? ''),
            'city'         => _hcf_str($d['City']         ?? ''),
            'state'        => _hcf_str($d['State']        ?? ''),
            'zip'          => _hcf_str($d['Postcode']     ?? ''),
            'country'      => _hcf_str($d['Country']      ?? ''),
        ];

        $response = _hcf_request(
            $creds,
            'PUT',
            "/accounts/{$creds['account_id']}/registrar/domains/{$domain}",
            ['registrant_contact' => $contact]
        );

        if (empty($response['success'])) {
            return ['error' => _hcf_error($response)];
        }

        _hcf_log($params, 'SaveContactDetails', $domain, 'SUCCESS');
        return ['success' => true];

    } catch (Exception $e) {
        _hcf_log($params, 'SaveContactDetails', 'exception', $e->getMessage());
        return ['error' => 'Failed to save contact details. Please check Module Log.'];
    }
}

// ─────────────────────────────────────────────────────────────────────────────
// GET EPP CODE
// Endpoint: GET /accounts/{account_id}/registrar/domains/{domain_name}
// The auth_code is returned inside the domain result object.
// ─────────────────────────────────────────────────────────────────────────────

function cloudflareDns_GetEPPCode(array $params): array
{
    try {
        $creds  = _hcf_creds($params);
        $domain = _hcf_domain($params);

        $response = _hcf_request($creds, 'GET', "/accounts/{$creds['account_id']}/registrar/domains/{$domain}");

        if (empty($response['success'])) {
            return ['error' => _hcf_error($response)];
        }

        $eppCode = _hcf_str($response['result']['auth_code'] ?? '');

        if ($eppCode === '') {
            return ['error' => 'Auth/EPP code not available. The domain may be locked or the code has not been generated yet. Try unlocking the domain first.'];
        }

        return ['eppcode' => $eppCode];

    } catch (Exception $e) {
        _hcf_log($params, 'GetEPPCode', 'exception', $e->getMessage());
        return ['error' => 'Failed to retrieve EPP code. Please check Module Log.'];
    }
}

// ─────────────────────────────────────────────────────────────────────────────
// GET REGISTRAR LOCK
// Endpoint: GET /accounts/{account_id}/registrar/domains/{domain_name}
// The `locked` boolean field indicates transfer lock status.
// ─────────────────────────────────────────────────────────────────────────────

function cloudflareDns_GetRegistrarLock(array $params): array
{
    try {
        $creds  = _hcf_creds($params);
        $domain = _hcf_domain($params);

        $response = _hcf_request($creds, 'GET', "/accounts/{$creds['account_id']}/registrar/domains/{$domain}");

        if (empty($response['success'])) {
            return ['error' => _hcf_error($response)];
        }

        $locked = (bool) ($response['result']['locked'] ?? false);
        return ['lockstatus' => $locked ? 'locked' : 'unlocked'];

    } catch (Exception $e) {
        _hcf_log($params, 'GetRegistrarLock', 'exception', $e->getMessage());
        return ['error' => 'Failed to retrieve lock status. Please check Module Log.'];
    }
}

// ─────────────────────────────────────────────────────────────────────────────
// SAVE REGISTRAR LOCK
// Endpoint: PUT /accounts/{account_id}/registrar/domains/{domain_name}
// ─────────────────────────────────────────────────────────────────────────────

function cloudflareDns_SaveRegistrarLock(array $params): array
{
    try {
        $creds  = _hcf_creds($params);
        $domain = _hcf_domain($params);

        // WHMCS sends 'locked' or 'unlocked' as the lockenabled value
        $lock = ($params['lockenabled'] === 'locked');

        if ($creds['test_mode']) {
            _hcf_log($params, 'SaveRegistrarLock', $domain, 'TEST MODE — ' . ($lock ? 'LOCK' : 'UNLOCK'));
            return ['success' => true];
        }

        $response = _hcf_request(
            $creds,
            'PUT',
            "/accounts/{$creds['account_id']}/registrar/domains/{$domain}",
            ['locked' => $lock]
        );

        if (empty($response['success'])) {
            return ['error' => _hcf_error($response)];
        }

        _hcf_log($params, 'SaveRegistrarLock', $domain, $lock ? 'LOCKED' : 'UNLOCKED');
        return ['success' => true];

    } catch (Exception $e) {
        _hcf_log($params, 'SaveRegistrarLock', 'exception', $e->getMessage());
        return ['error' => 'Failed to update registrar lock. Please check Module Log.'];
    }
}

// ─────────────────────────────────────────────────────────────────────────────
// PRIVATE HELPERS
// ─────────────────────────────────────────────────────────────────────────────

/**
 * Extract and validate credentials from WHMCS params.
 *
 * @throws RuntimeException
 */
function _hcf_creds(array $params): array
{
    $accountId = trim($params['AccountID'] ?? '');
    $apiToken  = trim($params['APIToken']  ?? '');

    if ($accountId === '' || $apiToken === '') {
        throw new RuntimeException('Cloudflare Account ID and API Token are both required. Please configure the module.');
    }

    return [
        'account_id' => $accountId,
        'api_token'  => $apiToken,
        'test_mode'  => !empty($params['TestMode']),
    ];
}

/**
 * Build a safe, lowercase domain string from WHMCS SLD+TLD params.
 *
 * @throws InvalidArgumentException
 */
function _hcf_domain(array $params): string
{
    $sld = strtolower(trim($params['sld'] ?? ''));
    $tld = strtolower(trim($params['tld'] ?? ''));

    if ($sld === '' || $tld === '') {
        throw new InvalidArgumentException('Domain SLD or TLD is missing.');
    }

    $domain = $sld . '.' . $tld;

    // Basic validation — must look like a real domain
    if (!preg_match('/^[a-z0-9]([a-z0-9\-]{0,61}[a-z0-9])?(\.[a-z]{2,})+$/', $domain)) {
        throw new InvalidArgumentException("Invalid domain name: {$domain}");
    }

    return $domain;
}

/**
 * Sanitize a generic string (strips HTML/tags, trims whitespace).
 */
function _hcf_str($value): string
{
    return htmlspecialchars(strip_tags(trim((string) $value)), ENT_QUOTES, 'UTF-8');
}

/**
 * Extract a human-readable error from a Cloudflare API response.
 * Handles all known Cloudflare error shapes.
 */
function _hcf_error(array $response): string
{
    // Standard errors array (most common)
    if (!empty($response['errors']) && is_array($response['errors'])) {
        $messages = [];
        foreach ($response['errors'] as $err) {
            $code = (int) ($err['code']    ?? 0);
            $msg  = _hcf_str($err['message'] ?? 'Unknown error');
            $line = $code > 0 ? "Error [{$code}]: {$msg}" : $msg;

            // Include nested error chain if present
            if (!empty($err['error_chain']) && is_array($err['error_chain'])) {
                foreach ($err['error_chain'] as $chain) {
                    $line .= ' → ' . _hcf_str($chain['message'] ?? '');
                }
            }

            $messages[] = $line;
        }
        return 'Cloudflare API: ' . implode('; ', $messages);
    }

    // Some endpoints return a top-level message string
    if (!empty($response['message'])) {
        return 'Cloudflare: ' . _hcf_str($response['message']);
    }

    // Fallback with hint to check logs
    return 'Cloudflare returned an unsuccessful response. Please check the WHMCS Module Log (Utilities → Logs → Module Log) for details.';
}

/**
 * Execute an HTTPS request to the Cloudflare API.
 * Enforces TLS verification, timeouts, and no redirects.
 *
 * @throws RuntimeException on cURL error or non-JSON response
 */
function _hcf_request(array $creds, string $method, string $endpoint, array $payload = []): array
{
    // Build full URL — for GET requests append query string if payload contains filter params
    $url = HCF_API . $endpoint;

    $headers = [
        'Authorization: Bearer ' . $creds['api_token'],
        'Content-Type: application/json',
        'Accept: application/json',
        'User-Agent: Hostnasi-WHMCS/' . HCF_VERSION,
    ];

    $ch = curl_init();
    curl_setopt_array($ch, [
        CURLOPT_URL            => $url,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT        => 30,
        CURLOPT_CONNECTTIMEOUT => 10,
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_SSL_VERIFYHOST => 2,
        CURLOPT_HTTPHEADER     => $headers,
        CURLOPT_FOLLOWLOCATION => false,
    ]);

    $method = strtoupper($method);

    if ($method === 'POST') {
        curl_setopt($ch, CURLOPT_POST, true);
        curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($payload));
    } elseif ($method === 'PUT') {
        curl_setopt($ch, CURLOPT_CUSTOMREQUEST, 'PUT');
        curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($payload));
    } elseif ($method === 'DELETE') {
        curl_setopt($ch, CURLOPT_CUSTOMREQUEST, 'DELETE');
    }
    // GET — no body needed

    $raw      = curl_exec($ch);
    $httpCode = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $curlErr  = curl_error($ch);
    curl_close($ch);

    if ($curlErr !== '') {
        throw new RuntimeException('Network error communicating with Cloudflare. Check server connectivity.');
    }

    if ($raw === false || $raw === '') {
        throw new RuntimeException('Empty response received from Cloudflare API.');
    }

    $decoded = json_decode($raw, true);

    if (json_last_error() !== JSON_ERROR_NONE) {
        throw new RuntimeException('Cloudflare API returned non-JSON response (HTTP ' . $httpCode . ').');
    }

    // Force success=false for HTTP 4xx/5xx even if body says otherwise
    if ($httpCode >= 400) {
        $decoded['success'] = false;
    }

    return $decoded;
}

/**
 * Write a redacted entry to the WHMCS Module Log.
 * API Token is NEVER written to the log.
 */
function _hcf_log(array $params, string $action, string $subject, string $result): void
{
    logModuleCall(
        'cloudflareDns',
        $action,
        [
            'domain'    => $subject,
            'AccountID' => $params['AccountID'] ?? '',
            'APIToken'  => '***REDACTED***',
            'TestMode'  => $params['TestMode']  ?? '',
        ],
        $result,
        [],
        ['APIToken']
    );
}

// =============================================================================
// DNS MANAGEMENT — GetDNS + SaveDNS
// Called by WHMCS when a client clicks "Manage DNS" on a domain in the
// client area, or when an admin uses the DNS management page in admin area.
//
// Cloudflare API endpoints used:
//   GET    /zones?name={domain}                       — resolve zone ID
//   GET    /zones/{zone_id}/dns_records               — list records
//   DELETE /zones/{zone_id}/dns_records/{id}          — remove old record
//   POST   /zones/{zone_id}/dns_records               — create new record
// =============================================================================

/**
 * GetDNS
 *
 * Returns the current DNS host records for a domain so WHMCS can display
 * them on the "DNS Management" page in the client area.
 *
 * WHMCS expects an array of records, each with:
 *   hostname  — subdomain part only (e.g. "mail", "", "www")
 *   type      — A | AAAA | CNAME | MX | TXT | NS | SRV | CAA
 *   address   — record value / content
 *   priority  — integer (MX only, else 0 or empty)
 *
 * @param  array $params  Standard WHMCS registrar params
 * @return array
 */
function cloudflareDns_GetDNS(array $params): array
{
    try {
        $creds  = _hcf_creds($params);
        $domain = _hcf_domain($params);

        // Resolve zone ID for this domain
        $zoneId = _hcf_dns_zone_id($creds, $domain);
        if (!$zoneId) {
            return array('error' => "Cloudflare zone for {$domain} not found. Please add the domain as a zone at dash.cloudflare.com first.");
        }

        // Fetch all DNS records (paginated, up to 1000)
        $records = _hcf_dns_list_records($creds, $zoneId);

        // Map Cloudflare record format → WHMCS format
        $whmcsRecords = array();
        foreach ($records as $rec) {
            $type     = strtoupper($rec['type'] ?? '');
            $fullName = strtolower($rec['name'] ?? '');
            $content  = $rec['content'] ?? '';

            // WHMCS wants the hostname relative to the domain
            // e.g. "mail.example.com" → "mail", "example.com" → ""
            if ($fullName === $domain) {
                $hostname = '';
            } elseif (substr($fullName, -(strlen($domain) + 1)) === '.' . $domain) {
                $hostname = substr($fullName, 0, strlen($fullName) - strlen($domain) - 1);
            } else {
                $hostname = $fullName; // fallback for unusual names
            }

            $whmcsRecords[] = array(
                'hostname' => $hostname,
                'type'     => $type,
                'address'  => $content,
                'priority' => (int) ($rec['priority'] ?? 0),
                // Store CF record ID so SaveDNS can delete by ID (passed back in the array)
                'recid'    => $rec['id'] ?? '',
            );
        }

        _hcf_log($params, 'GetDNS', $domain, 'SUCCESS — ' . count($whmcsRecords) . ' records returned');
        return $whmcsRecords;

    } catch (Exception $e) {
        _hcf_log($params, 'GetDNS', 'exception', $e->getMessage());
        return array('error' => 'Failed to retrieve DNS records. Please check Module Log.');
    }
}

/**
 * SaveDNS
 *
 * Saves the full set of DNS host records submitted by the client/admin.
 * WHMCS sends the complete desired record set — we must sync Cloudflare to match.
 *
 * Strategy:
 *   1. Delete all existing records that WHMCS manages (A, AAAA, CNAME, MX, TXT)
 *   2. Re-create every record from the submitted set
 *
 * This is the safest approach because WHMCS does not send record IDs on save —
 * it sends the entire desired state. Cloudflare's PUT requires an ID, so we
 * delete-and-recreate rather than attempting partial updates.
 *
 * @param  array $params  Standard WHMCS registrar params
 *                        $params['dnsrecords'] contains the new record set
 * @return array
 */
function cloudflareDns_SaveDNS(array $params): array
{
    try {
        $creds  = _hcf_creds($params);
        $domain = _hcf_domain($params);

        // Record types WHMCS DNS management handles — we only touch these
        $managedTypes = array('A', 'AAAA', 'CNAME', 'MX', 'TXT');

        // Resolve zone ID
        $zoneId = _hcf_dns_zone_id($creds, $domain);
        if (!$zoneId) {
            return array('error' => "Cloudflare zone for {$domain} not found. Please add the domain as a zone at dash.cloudflare.com first.");
        }

        // ── Step 1: fetch existing records and delete the managed ones ────────
        $existing           = _hcf_dns_list_records($creds, $zoneId);
        $existingProxyState = array();
        $deleted            = 0;
        $errors             = array();

        foreach ($existing as $rec) {
            $type = strtoupper($rec['type'] ?? '');
            if (!in_array($type, $managedTypes, true)) {
                continue; // leave NS, SOA, CAA, SRV etc. untouched
            }

            // Preserve current proxy state by (type + fqdn) so edits don't force orange cloud off.
            if (_hcf_dns_is_proxy_eligible($type)) {
                $existingName = strtolower(trim((string) ($rec['name'] ?? '')));
                if ($existingName !== '') {
                    $existingProxyState[$type . '|' . $existingName] = !empty($rec['proxied']);
                }
            }

            $recId    = $rec['id'] ?? '';
            $delResp  = _hcf_request($creds, 'DELETE', "/zones/{$zoneId}/dns_records/{$recId}");

            if (empty($delResp['success'])) {
                $errors[] = 'Delete failed for ' . $rec['name'] . ': ' . _hcf_error($delResp);
            } else {
                $deleted++;
            }
        }

        if (!empty($errors)) {
            // Log but continue — partial saves are better than no save
            _hcf_log($params, 'SaveDNS', $domain, 'DELETE_ERRORS: ' . implode('; ', $errors));
        }

        // ── Step 2: create every record from the submitted set ────────────────
        $dnsRecords = $params['dnsrecords'] ?? array();
        $created    = 0;

        foreach ($dnsRecords as $record) {
            $type     = strtoupper(trim($record['type']     ?? ''));
            $hostname = trim($record['hostname'] ?? '');
            $address  = trim($record['address']  ?? '');
            $priority = (int) ($record['priority'] ?? 10);

            // Skip empty or unsupported rows
            if ($address === '' || !in_array($type, $managedTypes, true)) {
                continue;
            }

            // Build FQDN for the record name
            if ($hostname === '' || $hostname === '@') {
                $name = $domain;
            } else {
                // Avoid double-appending the domain
                if (substr(strtolower($hostname), -(strlen($domain))) === $domain) {
                    $name = strtolower($hostname);
                } else {
                    $name = strtolower($hostname) . '.' . $domain;
                }
            }

            // Validate content minimally before sending to Cloudflare
            if (!_hcf_dns_validate_content($type, $address)) {
                _hcf_log($params, 'SaveDNS', $domain, "SKIP invalid {$type} content: {$address}");
                continue;
            }

            $payload = array(
                'type'    => $type,
                'name'    => $name,
                'content' => $address,
                'ttl'     => 1, // automatic
            );

            if (_hcf_dns_is_proxy_eligible($type)) {
                $proxyKey = $type . '|' . $name;
                $payload['proxied'] = $existingProxyState[$proxyKey] ?? true;
            }

            if ($type === 'MX') {
                $payload['priority'] = $priority > 0 ? $priority : 10;
            }

            $createResp = _hcf_request($creds, 'POST', "/zones/{$zoneId}/dns_records", $payload);

            if (empty($createResp['success'])) {
                $errors[] = 'Create failed for ' . $name . ' ' . $type . ': ' . _hcf_error($createResp);
            } else {
                $created++;
            }
        }

        if (!empty($errors)) {
            _hcf_log($params, 'SaveDNS', $domain, 'SAVE_ERRORS: ' . implode('; ', $errors));
            return array('error' => 'Some records could not be saved: ' . implode('; ', $errors));
        }

        _hcf_log($params, 'SaveDNS', $domain, "SUCCESS — deleted:{$deleted} created:{$created}");
        return array('success' => true);

    } catch (Exception $e) {
        _hcf_log($params, 'SaveDNS', 'exception', $e->getMessage());
        return array('error' => 'Failed to save DNS records. Please check Module Log.');
    }
}

// =============================================================================
// DNS-SPECIFIC PRIVATE HELPERS
// (prefixed _hcf_dns_ to avoid clashing with registrar helpers)
// =============================================================================

/**
 * Resolve a domain name to its Cloudflare Zone ID.
 * Tries active zones first, then all zones (handles pending state).
 *
 * @param  array  $creds
 * @param  string $domain
 * @return string  Zone ID or empty string if not found
 */
function _hcf_dns_zone_id(array $creds, string $domain): string
{
    // Try active zones first
    $response = _hcf_request($creds, 'GET', '/zones?name=' . urlencode($domain) . '&status=active&per_page=1');
    if (!empty($response['result'][0]['id'])) {
        return $response['result'][0]['id'];
    }

    // Retry without status filter (catches pending/paused zones)
    $response = _hcf_request($creds, 'GET', '/zones?name=' . urlencode($domain) . '&per_page=1');
    return $response['result'][0]['id'] ?? '';
}

/**
 * Fetch all DNS records for a zone, paginating through all pages.
 * Returns raw Cloudflare record arrays.
 *
 * @param  array  $creds
 * @param  string $zoneId
 * @return array
 */
function _hcf_dns_list_records(array $creds, string $zoneId): array
{
    $all        = array();
    $page       = 1;
    $totalPages = 1;

    do {
        $response = _hcf_request($creds, 'GET', "/zones/{$zoneId}/dns_records?per_page=100&page={$page}");

        if (empty($response['success'])) {
            break;
        }

        $batch      = $response['result']                       ?? array();
        $totalPages = $response['result_info']['total_pages']   ?? 1;

        foreach ($batch as $rec) {
            $all[] = $rec;
        }

        $page++;
    } while ($page <= $totalPages && $page <= 10); // max 1000 records

    return $all;
}

/**
 * Basic content validation per record type before sending to Cloudflare.
 * Returns false if the content is obviously invalid so we skip bad rows.
 *
 * @param  string $type
 * @param  string $content
 * @return bool
 */
function _hcf_dns_validate_content(string $type, string $content): bool
{
    if (strlen($content) > 4096) {
        return false;
    }

    switch ($type) {
        case 'A':
            return (bool) filter_var($content, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4);

        case 'AAAA':
            return (bool) filter_var($content, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6);

        case 'CNAME':
        case 'MX':
        case 'NS':
            // Must look like a hostname
            return (bool) preg_match('/^[a-zA-Z0-9\-\_\.]+$/', $content);

        case 'TXT':
            return $content !== '';

        default:
            return $content !== '';
    }
}

/**
 * Cloudflare only supports proxying for A, AAAA, and CNAME records.
 */
function _hcf_dns_is_proxy_eligible(string $type): bool
{
    return in_array(strtoupper($type), array('A', 'AAAA', 'CNAME'), true);
}