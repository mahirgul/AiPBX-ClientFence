# AiPBX SIP products for ClientFence

ClientFence uses the `AiPbxSip` Custom product adapter to provision one AiPBX
SIP extension per order. The adapter supports activation, suspension, resumption,
cancellation and mobile pairing. Cancellation retains the disabled account and
its extension so the order can be reopened safely.

## Pilot setup

Use ClientFence 1.0.63 and AiPBX 1.82.12 or newer with
`/api/v1/clientfence/{order_id}`. Starting with AiPBX 1.82.12, the optional
community **ClientFence SIP Orders** plugin takes its configuration from
**Integrations → Plugins** when enabled. For environment-file configuration,
add these settings to `/etc/ai-pbx.env` on the PBX:

```dotenv
AIPBX_CLIENTFENCE_EXTENSION_START=42000
AIPBX_CLIENTFENCE_EXTENSION_END=42099
AIPBX_CLIENTFENCE_PERMISSION_GROUP=4
AIPBX_CLIENTFENCE_OUTBOUND_GROUP=10
```

Reserve the range for ClientFence. Set up a **default-deny** calling permission
group and the outbound route group before accepting orders. Create one API token
with only `clientfence:write`, scoped to the ClientFence server's source IP.
Keep the same token record for existing orders. Keep the credential off product
forms and out of client-visible order configuration.

On the ClientFence server, add a file readable by both its web and scheduled-job
workers at `/etc/clientfence/aipbx-sip.php`. The file stays outside the web root.
A different path can be set via `CLIENTFENCE_AIPBX_CONFIG` in both runtimes.

```php
<?php
return [
    'url' => 'https://pbx.example.com',
    'token' => 'replace-with-your-dedicated-api-token',
];
```

1. Copy `library/Plugin/AiPbxSip/AiPbxSip.php` under the ClientFence
   library directory at `Plugin/AiPbxSip/AiPbxSip.php`.
2. Create a **Custom** product. In **Plugin Settings**, enter `AiPbxSip`.
   Start with manual activation for the first test order.
3. Copy `templates/mod_servicecustom_manage.html.twig` to the active client theme's
   `html/` directory. If that theme already has a custom service partial,
   merge the AiPBX section into it.
4. Activate the order in ClientFence. In AiPBX, open **Pending Changes** and
   apply the queued changes. The customer's service page can then generate a
   one-time mobile pairing link. AiPBX 1.82.12 or newer disables SIP and ends
   active calls on suspension or cancellation through the adapter. Apply queued
   changes after resuming and then pair again. Deleting an order releases its
   number after previous SIP registrations expire. Retry a deletion if AiPBX
   reports that registrations are still active.

If the adapter reports that an order was disabled in the PBX database but live
SIP deactivation could not be confirmed, retry the same operation. On PBX versions
that report this condition, the order status endpoint also returns
`live_sip_deactivation` so an operator can check the result after retrying.

Try activation twice, one inbound and one outbound call, suspension, resumption
and cancellation with a test customer before accepting paid orders. The client
interface issues a fresh pairing link on demand and does not expose the SIP
password or the PBX API token.

Run the adapter lifecycle checks locally with `php -n tests/lifecycle.php`. The test uses a stub cURL exchange and does not connect to a PBX.
