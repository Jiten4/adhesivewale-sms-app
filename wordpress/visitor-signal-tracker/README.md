# Visitor Signal Tracker

Passive visitor tracking, lead-intent scoring (HOT LEAD) and traffic-quality
filtering (HUMAN / BOT / VPN MISMATCH / INCOGNITO) for WordPress, with a CRM
webhook that only forwards clean HUMAN leads.

## File structure

```
visitor-signal-tracker/
├── visitor-signal-tracker.php      Bootstrap: constants, includes, hooks
├── uninstall.php                   Drops tables/options (if enabled in Settings)
├── README.md
├── includes/
│   ├── class-vst-settings.php      Defaults, sanitising, real client IP, IP masking
│   ├── class-vst-installer.php     dbDelta() tables, activation, upgrades
│   ├── class-vst-ua.php            OS / device / browser parsing + bot UA detection
│   ├── class-vst-geo.php           ip-api.com / ipinfo.io lookup, 7-day cache, connection type
│   ├── class-vst-quality.php       BOT > VPN MISMATCH > INCOGNITO > HUMAN classifier
│   ├── class-vst-recorder.php      Hits → visitors + sessions, hot-lead scoring, form submissions
│   ├── class-vst-rest.php          POST /vst/v1/collect, admin stats + visitor endpoints
│   ├── class-vst-tracker.php       Enqueues tracker.js (deferred), privacy-policy text
│   ├── class-vst-forms.php         Contact Form 7, WPForms, Elementor Pro, WooCommerce hooks
│   ├── class-vst-webhook.php       CRM webhook: queue, HMAC signature, retries, log
│   ├── class-vst-cron.php          Daily data-retention cleanup
│   └── class-vst-admin.php         Dashboard: Live Overview, Visitors, Settings, CSV export
└── assets/
    ├── js/tracker.js               Frontend tracker (vanilla JS, sendBeacon)
    ├── js/admin.js                 Visitor detail drawer + live refresh
    └── css/admin.css               Admin styles
```

## Install

1. Upload `visitor-signal-tracker.zip` in **Plugins → Add New → Upload Plugin** and activate.
2. Open **Visitor Signals → Settings**:
   - IP lookup: ip-api.com works without a key (45 lookups/min; each IP is cached for 7 days).
   - If your site is behind **Cloudflare**, set "Site is behind" to Cloudflare so real visitor IPs are used.
   - Add your **CRM webhook URL** (and optionally a signing secret).
3. If you use a page-cache plugin, tracking still works (the collector is a REST call, no nonces).

## How classification works

| Badge | Triggered by |
|---|---|
| **BOT** | crawler / tool user-agent, `HeadlessChrome`, `navigator.webdriver = true`, ≥ 8 pages in ≤ 60 s with zero interaction, datacenter IP with no interaction |
| **VPN MISMATCH** | IP flagged as proxy/VPN or hosting network, or the IP's timezone UTC offset ≠ the browser's timezone offset |
| **INCOGNITO** | storage-quota heuristic (Chromium), no service worker / OPFS (Firefox), OPFS error (Safari). Heuristic — not 100 % reliable |
| **HUMAN** | none of the above |

**HOT LEAD**: total sessions ≥ threshold (default 3), or a visit to a high-intent page
(`/contact`, `/checkout`, … configurable) without a form submission.

## Webhook payload

`POST` JSON with headers `X-VST-Event` and (if a secret is set)
`X-VST-Signature: sha256=<HMAC-SHA256 of the raw body>`.

```json
{
  "event": "form_submitted | hot_lead | test",
  "sent_at": "2026-11-30T16:35:33+00:00",
  "site": "https://example.com",
  "lead": { "submitted_at": "...", "source": "cf7", "form": "Contact form 1", "page": "/contact/",
            "fields": { "Name": "...", "Email": "...", "Phone": "..." } },
  "visitor": {
    "id": "uuid", "traffic_quality": "HUMAN", "quality_reasons": ["..."],
    "hot_lead": true, "hot_reason": "...", "form_status": "submitted",
    "identity": { "ip": "...", "city": "...", "region": "...", "country": "...", "isp": "...", "asn": "...", "connection_type": "Mobile Data", "ip_timezone": "Asia/Kolkata" },
    "device":   { "os": "Android 14", "device_type": "Mobile", "browser": "Chrome 129", "screen": "412 x 915", "browser_timezone": "Asia/Kolkata", "languages": "en-IN, hi" },
    "activity": { "first_seen": "...", "last_seen": "...", "total_sessions": 3, "total_pageviews": 9 }
  },
  "sessions": [ { "day": 1, "started": "...", "landing_page": "/", "referrer": "https://google.com/", "utm": {}, "pageviews": 3, "duration": 95, "pages": ["/", "/shop/"] } ]
}
```

Webhooks are sent ~30 s after the event (background cron), at most once per visitor per
event every 10 minutes, and retried 3 times (5 minutes apart) on failure. Only **HUMAN**
visitors are sent.

## Consent mode

Turn on **Wait for cookie consent** and call `VST.consent()` from your cookie banner
(or set the cookie `vst_consent=1`). Nothing is tracked before that.

## Privacy

The plugin stores personal data (IP, location, device details, form fields). Mention it in
your privacy policy (suggested text is added under **Settings → Privacy**), keep IP masking
and a retention period on, and use consent mode where the law requires it (e.g. GDPR; India's
DPDP Act requires notice and consent for personal data).
