# Apple Wallet — tarjeta de lealtad (.pkpass)

The plugin serves a signed Apple Wallet store card at
`GET /wp-json/haramara/v1/app/loyalty/wallet-pass?token=<card token>` (see
`Loyalty\WalletPass`). Everything is code except the signing identity: a Pass
Type ID certificate from the Apple Developer account and Apple's WWDR
intermediate. Until those are configured the endpoint answers 503,
`/app/config` reports `"wallet_pass": false`, and the customer app hides the
button — so this setup can happen any time after deploy, in any order.

The steps below are the ONLY manual work, ~15 minutes. Steps 1–2 happen on any
machine with openssl + the Apple Developer login; steps 3–4 on the server.

Account facts (verified 2026-08-09, during the identical Pacífica setup):
Team **codeCharmer LLC**, Team ID **`5AYU2BZ3D8`** — both businesses sign
under the same team. Portal login is the owner's Apple ID.

## 1. Apple Developer portal — create the Pass Type ID + certificate

1. https://developer.apple.com/account → **Certificates, Identifiers &
   Profiles → Identifiers** → `+` → **Pass Type IDs**.
2. Description `Haramara Lealtad`, identifier **`pass.mx.haramara.lealtad`**.
   ⚠️ The Identifier field **auto-prepends `pass.`** — type only
   `mx.haramara.lealtad`, and verify the exact string BEFORE clicking
   Continue: the identifier is immutable after registration (only the
   description stays editable).
3. Generate the CSR with openssl (no Keychain, no `.p12`, no export password —
   the private key is born as a PEM):

   ```bash
   openssl req -new -newkey rsa:2048 -nodes -keyout pass-key.pem -out haramara-pass.csr \
     -subj "/CN=Haramara Lealtad Pass/O=codeCharmer LLC/C=MX"
   ```

4. Open the new Pass Type ID → **Create Certificate**. Fill the optional
   **certificate Name** field (e.g. `Haramara Lealtad`) — otherwise the
   Certificates list shows a stale/wrong display name forever. Upload
   `haramara-pass.csr`, download `pass.cer`.
   ⚠️ Chrome may hold the download in a save dialog without writing the file —
   check the file's **mtime and subject**, not just its existence:
   `openssl x509 -inform DER -in pass.cer -noout -subject`.

## 2. Convert and pair-check the certificate

```bash
openssl x509 -inform DER -in pass.cer -out pass-cert.pem

# MUST: confirm the cert/key pair matches before shipping — the two hashes
# must be identical:
openssl x509 -noout -modulus -in pass-cert.pem | shasum
openssl rsa  -noout -modulus -in pass-key.pem  | shasum

cat pass-cert.pem pass-key.pem > haramara-pass.pem && chmod 600 haramara-pass.pem
```

Download Apple's WWDR intermediate — **G4** (certs issued since 2022 chain to
G4; the wrong generation makes iOS reject passes silently):

```bash
curl -sO https://www.apple.com/certificateauthority/AppleWWDRCAG4.cer
openssl x509 -inform DER -in AppleWWDRCAG4.cer -out wwdr-g4.pem   # valid to Dec 2030
```

⚠️ With this flow **the PEM on the server is the only copy of the private
key** (there is no Keychain backup). Keep a safe copy; losing it means revoke
+ reissue in the portal (~10 min — installed passes keep working, only
re-signing stops).

## 3. Upload to the server — OUTSIDE the webroot

The deploy rsyncs `wp-content` with `--delete` and chmods files 644, so the
certificates must never live under `public_html`:

```bash
ssh root@72.167.225.151
mkdir -p /home/haramara/private/wallet
# (copy haramara-pass.pem and wwdr-g4.pem into that directory, e.g. with scp)
chown -R haramara:haramara /home/haramara/private
chmod 700 /home/haramara/private /home/haramara/private/wallet
chmod 600 /home/haramara/private/wallet/*.pem
```

## 4. wp-config constants

`sudo -u <siteuser> wp` fails on this box (`wp` not in sudo's secure_path;
PHP-CGI answers "Only CLI access"). Use the deploy workflow's own pattern:

```bash
export WP_CLI_PHP_ARGS='-d memory_limit=512M'
WP="wp --path=/home/haramara/public_html --allow-root"
$WP config set HARAMARA_WALLET_PASS_TYPE_ID 'pass.mx.haramara.lealtad' --type=constant
$WP config set HARAMARA_WALLET_TEAM_ID '5AYU2BZ3D8' --type=constant
$WP config set HARAMARA_WALLET_CERT_PATH '/home/haramara/private/wallet/haramara-pass.pem' --type=constant
$WP config set HARAMARA_WALLET_WWDR_PATH '/home/haramara/private/wallet/wwdr-g4.pem' --type=constant
# Only if the key kept a passphrase (the flow above strips it):
# $WP config set HARAMARA_WALLET_CERT_PASSWORD '<passphrase>' --type=constant
chown haramara:haramara /home/haramara/public_html/wp-config.php   # wp-cli ran as root

# Flush caches or the flag flip is invisible for up to 5 min
# (/app/config is Cache-Control: public, max-age=300):
$WP cache flush
```

Like the Twilio credentials, these are constants-only by design — never stored
in the database. **A wp-config rebuild loses them** (same gap documented for
the Twilio constants in the recovery notes).

## 5. Verify

```bash
# Config flag flips:
curl -s https://haramara.cafe/wp-json/haramara/v1/app/config | jq .wallet_pass
# → true

# A real pass (grab a token by registering a throwaway member):
TOKEN=$(curl -s -X POST -H 'Content-Type: application/json' \
  -d '{"device": "wallet-verify"}' \
  https://haramara.cafe/wp-json/haramara/v1/app/loyalty/register | jq -r .token)
curl -s -o /tmp/lealtad.pkpass \
  "https://haramara.cafe/wp-json/haramara/v1/app/loyalty/wallet-pass?token=$TOKEN"
file /tmp/lealtad.pkpass          # → Zip archive data
unzip -l /tmp/lealtad.pkpass      # → pass.json, manifest.json, signature, 5 PNGs — 8 files

# Identifiers must match the certificate exactly:
unzip -oq /tmp/lealtad.pkpass -d /tmp/lealtad
jq '{passTypeIdentifier,teamIdentifier}' /tmp/lealtad/pass.json

# Full-chain check — rules out ALL silent-rejection causes. Verifying with
# -CAfile of only the WWDR fails with "unable to get issuer certificate";
# that's expected — append Apple's root:
curl -s -O https://www.apple.com/appleca/AppleIncRootCertificate.cer
openssl x509 -inform DER -in AppleIncRootCertificate.cer -out apple-root.pem
cat wwdr-g4.pem apple-root.pem > chain.pem
openssl smime -verify -inform DER -in /tmp/lealtad/signature \
  -content /tmp/lealtad/manifest.json -CAfile chain.pem -purpose any
# → Verification successful
```

Real-device test: AirDrop `/tmp/lealtad.pkpass` to an iPhone, or tap
"Agregar a Apple Wallet" on the Lealtad tab in the app. Then scan the pass QR
on the POS Lealtad screen and stamp — that proves token-shape compatibility
end to end.

### Diagnosis by error code

- `haramara_wallet_not_configured` (503) — constants missing/empty; re-check §4.
- `haramara_wallet_cert_unreadable` (503) — path/permissions; also check the
  PHP-FPM pool's **`open_basedir`** (it may exclude `/home/<user>/private` —
  if so, add the path to the pool config).
- `haramara_wallet_unavailable` (503) — ZipArchive or openssl missing from the
  PHP build.
- Silent iOS rejection with a valid chain ⇒ (a) wrong WWDR generation,
  (b) `passTypeIdentifier`/`teamIdentifier` mismatch vs the certificate, or
  (c) an expired certificate.

## Phase 2 (plugin 1.2.0): automatic stamp updates

Passes now update themselves. Each pass carries `webServiceURL`
(`rest_url('haramara/v1/wallet')`) and a per-pass `authenticationToken`;
devices register with `Loyalty\WalletWebService` (registrations live in the
`{prefix}haramara_wallet_devices` table, schema gen 3), and every stamp or
redeem fires a direct APNs push authenticated with the SAME pass certificate —
no `.p8` key, no new constants, no configuration beyond the four above.
Wallet then silently re-fetches the pass (`Last-Modified`/304 aware).

Two operational notes:

- **Passes added before 1.2.0 have no `webServiceURL`** — they update after
  being re-added once ("Agregar a Apple Wallet" again; same serial, replaces
  in place).
- The push goes out inline during the POS stamp/redeem request over HTTP/2
  (`api.push.apple.com`, client cert = the combined PEM). APNs failures are
  logged under `WP_DEBUG` and never fail the stamp; a 410 response prunes the
  dead registration.

Quick prod check that the web service is alive (config-independent):

```bash
BASE=https://haramara.cafe/wp-json/haramara/v1
curl -s -o /dev/null -w '%{http_code}\n' -X POST "$BASE/wallet/v1/log" \
  -H 'Content-Type: application/json' -d '{"logs":[]}'          # 200
curl -s -o /dev/null -w '%{http_code}\n' \
  "$BASE/wallet/v1/devices/deadbeefdeadbeef/registrations/pass.mx.haramara.lealtad"  # 204
curl -s -o /dev/null -w '%{http_code}\n' -X POST \
  "$BASE/wallet/v1/devices/deadbeefdeadbeef/registrations/pass.mx.haramara.lealtad/notaserialx" \
  -H 'Authorization: ApplePass forged' -d '{"pushToken":"x"}'   # 401
```

End-to-end without a device: download a pass (§5), read `authenticationToken`
from its `pass.json`, register a fake device with it (expect 201), fetch
`/wallet/v1/passes/…/{serial}` with `Authorization: ApplePass <token>`
(expect a `.pkpass`), then stamp via the POS and re-fetch to see the new
seal lit in `strip@3x.png` (and the count on the back, `backFields`).

Two proxy-cache facts from pacifica's first prod verification (2026-08-09),
which apply verbatim here — same cPanel/NGINX stack: every web-service and
loyalty-card response is deliberately `no-store`, because the NGINX proxy
caches any GET without explicit cache headers — a stale registrations listing
made a device "miss" an update until the cache was busted. And don't expect
304s through the proxy: NGINX strips `If-Modified-Since` on its cache path,
so PHP re-serves full 200s; the conditional path still works on
direct/unproxied setups and costs nothing.

## Phase 3 (plugin 1.5.0): avisos

The owner can send a short notice to the passes in guests' wallets from
wp-admin → **Haramara → Tarjetas y avisos → Avisos** (`Loyalty\Notices`,
screen in `Admin\LoyaltyDesk`). No new
configuration: it rides the Phase 2 web service and the same certificate.

How it reaches an iPhone:

1. The back of the pass has one field, **Aviso** (`key: notice`), the only
   field with a `changeMessage` (`%@`, so the notification is exactly the
   notice). Until the first notice it reads "Aquí llegan los avisos de
   Haramara."
2. Sending stores the text, then pushes every registered device over APNs —
   the same empty push a stamp sends (`WalletWebService::push_batch()` /
   `push_serial()`).
3. The phone asks the web service what changed. A notice counts as a change:
   `WalletWebService::last_updated()` is the newer of the card's own last
   stamp and the notice its pass carries, and that one number is the
   `lastUpdated` tag, what `passesUpdatedSince` is compared with, and the
   pass's `Last-Modified`.
4. The phone downloads the pass again; iOS sees the Aviso value changed and
   shows it on the lock screen.

Two ways to send: **to every pass**, or **to one card** (paste its code or
link, or look it up in «Barra» and tap «Enviarle un aviso») — the way to try a
notice on one phone first. A pass shows the newer of the last broadcast and
the last notice sent to that card alone.

**From the counter (plugin 1.6.0).** The POS app's Lealtad tab has an
«Avisos» side that sends through the same engine (`Loyalty\NoticeRoutes`):

- `GET pos/loyalty/notices` — how many phones a notice would reach now (every
  pass, or one card with `?token=`), whether whoever is signed in at the
  counter will be asked for a supervisor, and the last six notices with their
  counts.
- `POST pos/loyalty/notice` — `text`, optional `text_en`, optional `token` for
  one card, `idempotency_key`. Answers the sent notice with its counts.

A scanned card has «Enviarle un aviso», which addresses the notice to that
card alone. The tablet's account already holds the capability the wp-admin
panel asks for, but the tablet is shared, so where NIPs are in use (at least
one person can sign in with one) the sender must be a supervisor: signed in
as one, or approved by one through the POS's step-up sheet (the authorization
is bound to the `notice` action). With no NIPs configured there is nobody to
ask, and the account's capability is the whole check. The send is guarded by
the idempotency key like a sale: a retry after a timeout answers with the
notice that went out instead of being refused as a repeated text. wp-admin's
history shows «POS» under the date of a notice sent this way, with the
person's name when NIPs are in use.

Delivery is batched. The send request pushes for at most ~5 s; anything left
goes to WP-Cron (`haramara_loyalty_notice_continue`), which keeps going ~20 s
per run. Every batch records its cursor, so a run that dies resumes where it
stopped; opening the Lealtad screen re-queues a delivery whose cron event was
lost. Three transport failures in a row stop a batch (APNs unreachable) rather
than spending a timeout per phone.

What the screen's numbers mean:

- **Teléfonos avisados** — devices APNs accepted the push for (HTTP 200), of
  those registered when the notice was sent. A device APNs reports gone (410)
  is counted as failed and its registration removed.
- **Pases actualizados** — cards whose phone has downloaded the pass since the
  notice (`_haramara_wallet_fetched`, written by the web service). This is
  the proof the notice arrived. A pass that updated on a phone that showed
  nothing means notifications are off for that pass on that phone.

Things to know:

- **Only passes in Wallet get notices.** A guest who only has the web card in
  the browser cannot be reached (an iPhone accepts website notifications only
  for a site added to the Home Screen).
- **The same text twice is refused.** iOS notifies when the field's value
  changes; an identical notice would arrive in silence.
- **Passes already installed need nothing.** A pass that updates itself
  (added since 1.2.0) downloads the whole pass on its next update, so it gets
  the Aviso field then — by a notice or by a stamp. Apple's documentation does
  not say whether iOS alerts when a field appears for the first time (as
  opposed to changing), so the first notice on a pass that has not updated
  since this shipped may arrive without an alert. To be sure, refresh the pass
  first (in Wallet: the card → ⋯ → Pass Details → pull down) or send a second
  notice.
- **On the phone**, the switch is per pass: Wallet → the card → ⋯ → Pass
  Details → **Allow Notifications** (and **Automatic Updates**). Focus modes
  and the system-wide Wallet notification setting also apply.
- **Do not fire several in a row while testing.** Developers report that iOS
  slows down a pass that is pushed many times in a short while (Apple does not
  document a limit).
- The pass is in Spanish, so the notice is sent in Spanish.
- `haramara_wallet_pre_push` (filter) answers a push without sending it —
  for a local copy or staging, where no real phone should be nudged.

Checked locally (WordPress Playground, a throwaway signing identity, the
filter above standing in for APNs): storing; the field and its changeMessage
in the signed pass; 204/304 before a notice and 200 with the new pass after;
one-card sends touching only that card; 152 fake devices across the inline
batch and real WP-Cron, each pushed once; a dead request resumed; 410 pruning;
an unreachable push service. **Not checked: a real iPhone and real APNs** — the
lock-screen alert itself is first seen on the owner's phone.

## Phase 4 (plugin 1.7.0): the seals on the pass

The front of the pass is the web card's face: the track of brand seals, one
lit per visit, over the QR. No figures on the front.

- **The strip.** `Loyalty\SealStrip` draws `strip.png` (375 × 144),
  `strip@2x.png` and `strip@3x.png` for each card when its pass is built.
  Apple's guide gives 375 × 144 points as the strip slot "for gift cards and
  coupons" and 375 × 123 "in all other cases", and scales an image to fill
  the slot, cropping the rest; a store card is the gift-card style, and the
  track keeps 13 points clear above and below so no seal is cut in the
  shorter slot either. The track follows the web
  card (`track()` in `assets/js/loyalty.js`): ten seals while no goal is set,
  starting over after the tenth; with a goal, that many seals, counting
  toward the next reward. Ten come out as two rows of five.
- **The two seals** are `assets/wallet/seal-on.png` and `seal-off.png`
  (240 px): the theme's `logo-haramara.webp` exactly as the web card draws it
  (`.hm-tarjeta__sello` in the theme's `theme.css` — the unlit one through
  `saturate(0.3) brightness(0.45)`, each in its ring), on the pass's ground,
  `rgb(13,12,10)`. To remake them after a logo change, render those two
  states at 232 px with a 4 px ring on that ground and save each as a 240 px
  PNG; `SealStrip::GROUND`, the two files and the pass's `backgroundColor`
  must stay the same colour or the strip shows an edge.
- **What moved.** The count («Sellos») and «Recompensas canjeadas» are on the
  back, under «Aviso»; the latter only once there is a goal or something was
  redeemed. With a reward waiting the front gets one line («Recompensa lista ·
  Pídela en barra»). The pass's `description` carries the seal count, which is
  what VoiceOver reads. Under the QR: «Muéstralo en barra al pagar.» (the
  barcode's `altText`, used as a caption: the token is far too long to be the
  typed-in code Apple has in mind for it). The pass
  still never says what the reward is or what earns a seal.
- **Needs GD** (`imagecreatetruecolor`, `imagepng`). Without it, or with a
  goal above 40 seals, the pass is built as before: the two counters on the
  front, no strip.
- **Passes already on phones.** A new look is not a change any one card knows
  about, so `WalletPass::DESIGN` numbers the design, and
  `WalletWebService::maybe_refresh_design()` notices a new number on the first
  request after a deploy: it moves the clock every card is compared against
  (`haramara_wallet_refresh`, part of `last_updated()`) and nudges every
  registered phone through WP-Cron (`haramara_wallet_refresh`, 60 phones per
  ~20 s run). «Aviso» does not change, so no phone shows a notification. The
  same happens when the owner changes the goal, because the goal sets how
  many seals the face has. A phone the nudge misses gets the new pass with
  its next stamp, or by hand: Wallet → the card → ⋯ → Pass Details → pull
  down. **Bump `WalletPass::DESIGN` whenever the pass's look changes.**

Checked locally (WordPress Playground, a throwaway signing identity,
`haramara_wallet_pre_push` standing in for APNs): the bundle, its manifest
hashes and strip sizes; seals lighting stamp by stamp, a full card, and the
start-over after ten; a goal of five with one and two rewards waiting; the
fallback without a strip; 304 before a design bump and 200 after, with both
stand-in phones nudged once. **Not checked: how Wallet itself draws the pass
on an iPhone** — the strip's place under the logo and the caption under the
QR follow Apple's documented layout, and only a real phone shows them.

## Phase 5 (plugin 1.10.0): avisos a grupos de tarjetas

The server can send a notice to **groups of cards chosen by sellos**, each
group with its own text. No screen offers it yet: this phase is the engine
and its two routes.

Why it is not a filter on the notice to everyone: that notice lives in ONE
shared option that every pass reads, so a card "left out" would still show it
the next time its pass redraws — its next sello. A group's notice is written
on each card instead (`_haramara_notice`, with its id beside it in
`_haramara_notice_id`), before the first phone is nudged, and only the phones
of the cards that carry that id are nudged.

- **Sellos means the seals lit on the card now** (`Audience::sellos()`, which
  asks `SealStrip::track()`): 12 stamps with no reward rule is 2, a full card
  is 10, and with a rule the count follows the balance. One place decides it;
  change it there.
- **A group is fixed when it is sent.** A card that reaches that number of
  sellos afterwards does not get the notice.
- `GET pos/loyalty/audience` — the full card's size and, per card a phone
  holds, its id, short code, sellos lit and phones. No card token and no
  member key; `no-store`.
- `POST pos/loyalty/notice/groups` — `groups` (up to five: `from`, `to`,
  `text`, optional `text_en`), optional `include` / `exclude` (ids from the
  audience; exclude wins), plus `authorization` and `idempotency_key` as on
  `POST pos/loyalty/notice`. It answers `batch` (the id of the send's first
  notice) and one row per group, in the order asked.
- **It has its own route on purpose.** A field added to `POST
  pos/loyalty/notice` would be ignored by a server that does not know it yet,
  and a notice meant for a few cards would go to every pass. An unknown route
  answers 404 and sends nothing. For the same reason wp-admin's form handler
  now refuses a "send to" choice it does not know.
- **Everything is checked before anything is stored**: the ranges, that no
  two groups share a number of sellos (a card shows one notice), every text,
  and that every card named exists.
- A card that already shows a group's exact text is skipped and counted
  (`audience.skipped`): iOS would update it in silence. If that leaves nobody
  the send is refused as a duplicate. A group that reaches no card comes back
  with id 0 and is not stored; the others go out.
- The history keeps one entry per group, with the range and the counts
  (`audience`) — never the list of cards.
- **A later notice to everyone replaces a group's notice** on its cards, and
  the other way round: a card shows whichever is newer.
- The groups of one send share the five-second budget of the request; what
  is left continues on WP-Cron from where it stopped, as before.

Rolling back to a plugin older than 1.10.0: wait until no notice reads
«Enviando…». An older version does not know a group's entry and would finish
delivering it as a notice to everyone: every phone is nudged to refresh. The
text stays on the group's cards only, so the other phones refresh in silence.

Avisos a grupos — checked locally (WordPress Playground,
`haramara_wallet_pre_push` standing in for APNs, a local answer standing in
for Google): cards at 2, 3, 4 and 12 sellos landing in the right groups, with
and without a reward rule (goals of 10 and 5); cards outside a group, and a
card that reached the range after the send, still without the notice after
their next sello; keep and leave out; 60 phones across two groups with a slow
push service — the request stopped part way and WP-Cron finished it, each
phone pushed once; a replayed key sending nothing; every refusal storing
nothing. On production's MySQL only the query that picks a group's phones
was run, read-only and with a notice id that matches nothing (it joins the
registrations table to the cards' meta; both columns share a collation).
**Not checked: a real iPhone, real APNs, real Google, or a real send on
MySQL.**
