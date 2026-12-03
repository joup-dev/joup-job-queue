# Joup JobQueue Pro licensing

Copyright John Upchurch. Licensed under MIT. Retain copyright and license notices.

## Entering a license

Open **Settings > Joup JobQueue > License**. Paste the complete license into
**License Key**, then choose **Save License**. The page shows Free, Valid, Expired
or Invalid. An authentic license also shows its expiry and customer, if provided.
An invalid replacement leaves the previous saved license in place and shows an
error. **Remove License** clears licensing without deleting Jobs or settings.

A valid license enables **System Cron > Multi-Process (Pro)**. Select that mode
and save the System Cron settings to use it. A license does not automatically
change the chosen execution mode. WP-Cron intentionally has no Multi-Process
mode, even when licensed. Use System Cron for native concurrent Runners.

License expiry is inclusive through 23:59:59 UTC on the signed date. The plugin
verifies expiry offline against the server's clock. No license server, scheduled
expiry task or internet connection is required. PHP OpenSSL support is required
for Pro verification; free Single-Process execution remains available without it.

When a license is missing, invalid or expired, new invocations use Single-Process
instead of a saved Pro mode. The stored mode is not deleted. Existing invocations
retain their request-local license snapshot; their date check is repeated after
UTC midnight. Licensing does not terminate an executing Job. Saving or removing
a license refreshes the admin request's snapshot; later web and CLI invocations
read the saved value. There is no online revocation or site-activation count.

## License format and verification

A license has three unpadded base64url components:

```text
JQ1.<JSON payload>.<RSA/SHA-256 signature>
```

The signature covers `JQ1.` followed by the exact encoded payload. The algorithm
is fixed by the verifier, not chosen by license input. JSON contains:

```json
{
  "product": "joup-queue",
  "edition": "pro",
  "license_id": "publisher-assigned-identifier",
  "customer": "Customer name",
  "expires": "20271231"
}
```

The plugin verifies the signature using its embedded public key before trusting
these fields. It checks the product, edition, actual calendar date and bounded
field sizes. Expiry and customer information are not displayed from forged data.
Line wrapping is accepted; the saved token has whitespace removed only after
successful verification. The signed payload is readable, not encrypted.

`JobQueueLicenseVerifier` handles cryptography and UTC dates without WordPress.
`JobQueueLicense` loads `joup_queue_license` through Options, reads it once per
request and caches verification until the UTC date changes or the option is saved.
`JobQueueLicenseAction` validates form commands. The WordPress Settings adapter
registers a separate option group and supplies authorization and nonce fields;
the License view renders escaped data without WordPress calls.

The old nonblank `JOUP_QUEUE_PRO_LICENSE` constant no longer grants entitlement.
Settings validation, the Manager factory, the native Manager and the process
launcher all enforce valid signed licensing. Native Runner startup is also gated.
Offline signatures cannot prevent a user from changing their copy of PHP code.

## Issuing licenses

For a publisher WordPress settings page or authenticated REST issuance, install
[Joup LicenseManager](../../licenseissuer/README.md). It reuses the same signing
service and existing private key; no issuer belongs on customer sites.

The publisher CLI is `tools/joup-queue-license.php` in the repository root.
Run Composer install for `plugins/licenseissuer` before issuing through the CLI.
It is outside every plugin source folder and is not included in plugin packages.
The plugin must contain only the public verification key, never the private key.

This checkout's signing keys are stored in the local, Git-ignored private folder:

- Private: `plugins/joup-queue/private/queue-license-private.pem` (owner access only).
- Public: `plugins/joup-queue/private/queue-license-public.pem` (embedded in the verifier).

The private folder is excluded from Git and plugin packages. It is local signing
material, not a deployable plugin directory. Back up the private key securely. It is needed to issue licenses accepted by this
public key. Do not generate a replacement pair for each license or distribute
private signing material to customers.

From the repository root, issue a license with:

```sh
php tools/joup-queue-license.php issue \
  --private-key=plugins/joup-queue/private/queue-license-private.pem \
  --expires=20271231 \
  --customer="Customer name"
```

The tool prints only the signed license. A random license ID is generated unless
`--license-id=ID` is supplied. Dates before today and invalid dates are rejected.
Keep the printed license for your customer records; the issuer has no database.

To create a new signing authority deliberately, use new output paths:

```sh
php tools/joup-queue-license.php keygen \
  --private-key=/secure/existing-folder/new-private.pem \
  --public-key=/secure/existing-folder/new-public.pem
```

Existing files are never overwritten. Key generation uses RSA 3072 bits and
creates the private file with owner-only permissions. Before distributing a new
signing authority, deliberately update the embedded public key and plan how
existing licenses will be handled. The plugin does not trust public keys supplied
alongside a customer's license.
