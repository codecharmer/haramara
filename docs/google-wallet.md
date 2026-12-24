# Google Wallet — tarjeta de lealtad

The Android twin of the Apple pass (`docs/apple-wallet.md`). Where Apple hands
the phone a signed file, Google keeps the pass on its own servers:
`Loyalty\GoogleWallet` creates one *loyalty class* (the program) and one
*loyalty object* per card through the Google Wallet REST API, and rewrites the
object after every stamp, redeem or undo. A guest on Android taps Google's
"Add to Google Wallet" button on `/lealtad`, the server answers
`GET /wp-json/haramara/v1/app/loyalty/google-wallet?token=<card token>` with
`{"save_url": "https://pay.google.com/gp/v/save/<signed JWT>"}`, and the phone
opens that link.

Everything is code except the two things only the owner can obtain: a Google
Wallet **Issuer account** and a **service-account key**. Until both are
configured the route answers 503, `/app/config` reports
`"google_wallet": false`, and the card page shows no button. The plugin can be
deployed any time before this setup.

> **Nothing here has run against Google.** No Issuer account existed when this
> was built (plugin 1.4.0, December 2026). The request shapes were checked
> against Google's published API schema and guides, and the whole flow was
> exercised against a local stand-in for Google's API — see
> [What was and was not verified](#what-was-and-was-not-verified). The first
> real save (step 7) is the real test.

## What the owner must do

Steps 1–5 happen in a browser with the Google account that should own the
program; step 6 on the server; step 8 is a request to Google with no promised
turnaround. Budget about 30 minutes plus Google's review.

### 1. Create the Issuer account

1. Open the Google Pay & Wallet Console —
   https://pay.google.com/business/console — signed in with the Google account
   that should be the **Admin** of the program (the café's, not a personal one
   that may leave).
2. Enter the public business name (`Haramara Café`) and accept the Google
   Wallet API Additional Terms of Service.
3. On the dashboard, in the **Google Wallet API** card, choose **Create a
   pass** → **Build your first pass**, and accept the Google Wallet API Terms
   of Service. That creates the Issuer account.
4. Note the **Issuer ID** shown on the Google Wallet API page — a long number.
   It goes into wp-config in step 6.

### 2. Complete the Business Profile

In the same console: **Business Profile** in the left navigation. Enter the
business information and set up (or select) a payments profile to identify the
business. Google will not grant publishing access (step 8) without it, so it is
worth starting now.

### 3. Google Cloud project — enable the API

1. https://console.cloud.google.com — create a project (e.g.
   `haramara-lealtad`) or pick an existing one with the project menu at the top.
2. Open https://console.cloud.google.com/apis/library/walletobjects.googleapis.com
   and click **Enable**.

### 4. Service account and key

1. https://console.cloud.google.com/iam-admin/serviceaccounts/create — give it
   a name (e.g. `haramara-lealtad`). Copy the e-mail address shown under
   "Service account ID" (`…@….iam.gserviceaccount.com`). Click **Done**; the
   optional role steps are not needed.
2. Open the new service account → **Keys** → **Add key** → **Create new key**
   → **JSON** → **Create**. A `.json` file downloads.

⚠️ That file is the only copy of the private key, and anyone holding it can
create and change the café's passes. Keep it out of e-mail, chat and the
repository. Losing it is not serious — delete the key in the console and create
another; passes already saved keep working.

### 5. Authorise the service account as an issuer

Back in the Google Pay & Wallet Console: **Users** → **Invite a user** → paste
the service account's e-mail → **Access level: Developer** → **Invite**.

Without this step every API call is refused, and wp-admin → Lealtad → Estado
will show Google's own message under "Último error de Google Wallet".

### 6. Server — key outside the webroot, then the constants

The deploy rsyncs `wp-content` with `--delete` and chmods files 644, so the key
must never live under `public_html`. It goes next to the Apple certificates:

```bash
ssh root@72.167.225.151
mkdir -p /home/haramara/private/wallet
# (copy the downloaded JSON key into that directory as google-wallet.json, e.g. with scp)
chown -R haramara:haramara /home/haramara/private
chmod 700 /home/haramara/private /home/haramara/private/wallet
chmod 600 /home/haramara/private/wallet/google-wallet.json
```

Then the constants, with the same wp-cli pattern as the Apple pass (`sudo -u
<siteuser> wp` fails on this box):

```bash
export WP_CLI_PHP_ARGS='-d memory_limit=512M'
WP="wp --path=/home/haramara/public_html --allow-root"
$WP config set HARAMARA_GOOGLE_WALLET_ISSUER_ID '<issuer id from step 1>' --type=constant
$WP config set HARAMARA_GOOGLE_WALLET_KEY_PATH '/home/haramara/private/wallet/google-wallet.json' --type=constant
# Keep the button away from guests until Google approves (step 8):
$WP config set HARAMARA_GOOGLE_WALLET_DEMO true --raw --type=constant
chown haramara:haramara /home/haramara/public_html/wp-config.php   # wp-cli ran as root

# Flush caches or the flag flip is invisible for up to 5 min
# (/app/config is Cache-Control: public, max-age=300):
$WP cache flush
```

Constants only, by design — like the Apple and Twilio credentials, nothing is
stored in the database. **A wp-config rebuild loses them.**

| Constant | Meaning |
|---|---|
| `HARAMARA_GOOGLE_WALLET_ISSUER_ID` | The Issuer ID (digits only). |
| `HARAMARA_GOOGLE_WALLET_KEY_PATH` | Absolute path of the service-account JSON key. |
| `HARAMARA_GOOGLE_WALLET_DEMO` | Optional. `true` while Google has not granted publishing access: the pass works, but guests are not offered the button. Remove it to go live. |

Leaving `HARAMARA_GOOGLE_WALLET_DEMO` out is allowed — the button then shows to
every Android guest as soon as the other two exist. Do not do that before step
8 is approved: in Google's demo mode a guest's tap ends in an error at Google.

### 7. Verify — the first real pass

```bash
# Configured, but not offered to guests while DEMO is set:
curl -s https://haramara.cafe/wp-json/haramara/v1/app/config | jq .google_wallet
# → false   (true once HARAMARA_GOOGLE_WALLET_DEMO is removed)

# A save link for a throwaway card:
TOKEN=$(curl -s -X POST -H 'Content-Type: application/json' \
  -d '{"device": "google-wallet-verify"}' \
  https://haramara.cafe/wp-json/haramara/v1/app/loyalty/register | jq -r .token)
curl -s "https://haramara.cafe/wp-json/haramara/v1/app/loyalty/google-wallet?token=$TOKEN" | jq .
# → {"save_url": "https://pay.google.com/gp/v/save/eyJ…"}
```

wp-admin → Haramara → Lealtad → Estado shows **Google Wallet: En pruebas** and
the preview address. If the `curl` answers an error instead, the Estado block
shows what Google said.

Then on an **Android phone signed in to the Google account from step 1** (or a
test account added in the Google Wallet console):

1. Open `https://haramara.cafe/lealtad/?google-wallet=1`, create a card, tap
   the Google button, save the pass. In demo mode its title carries
   "[TEST ONLY]" — that is Google's label, and it goes away with step 8.
2. Stamp the card (scan its QR with a team phone, or wp-admin → Tarjetas y
   avisos) and watch the count change in Google Wallet.
3. The customer app: install the team's preview build on the same phone (see
   [The customer app before approval](#the-customer-app-before-approval--the-teams-preview-build)),
   open **Lealtad**, tap the Google badge under the QR and save the pass. This
   is the first time that button meets a real phone, so also look at how the
   badge is drawn and whether the tap lands in Google Wallet or in the browser.

Because none of this could be tried beforehand, look at these on that first
pass and report anything off:

- The pass saves at all — i.e. Google accepts a save link that only *names* an
  object created through the API.
- The logo appears (Google fetches
  `…/haramara-core/assets/wallet/google-logo.png` from the live site).
- Front of the pass: **Sellos** with the count, the QR, and the card's short
  code (`AB12CD34`) under the QR — not the full card link.
- With a rule set (Ajustes → Lealtad): **Sellos 3/8** and **Recompensas 1**.
  If "Recompensas" is cut off on a small phone, shorten the label in
  `GoogleWallet::COPY`.
- On a phone set to English the labels read Stamps / Rewards / How it works.
- Scanning the pass's QR with a team phone opens the card page with the bar
  controls, and the POS Lealtad scanner accepts it.
- How long the count takes to change after a stamp (it arrives without a
  notification, by design).

### 8. Request publishing access

A new Issuer account is in **demo mode**: passes can be saved only by the
account's own Admin / Developer users and by the test accounts added in the
console, and every pass is labelled "[TEST ONLY]".

1. Google Pay & Wallet Console → **Google Wallet API**. With the Business
   Profile complete (step 2) and at least one class created (step 7 does it),
   the "Get publishing access" box offers **Request publishing access**.
2. Click it. Google reviews the Issuer account and notifies the Admin; it
   publishes no turnaround time.

### 9. Go live

When Google confirms:

```bash
export WP_CLI_PHP_ARGS='-d memory_limit=512M'
WP="wp --path=/home/haramara/public_html --allow-root"
$WP config delete HARAMARA_GOOGLE_WALLET_DEMO --type=constant
chown haramara:haramara /home/haramara/public_html/wp-config.php
$WP cache flush
curl -s https://haramara.cafe/wp-json/haramara/v1/app/config | jq .google_wallet   # → true
```

Estado now reads **Google Wallet: Activo** and every Android guest sees the
button on their card.

## What stays in demo mode until Google approves

| | Before approval (demo) | After approval |
|---|---|---|
| Who can save the pass | The Issuer account's Admin/Developer users and its test accounts | Any Google account |
| Pass title | Carries "[TEST ONLY]" | Clean |
| Button on `/lealtad` for guests | Hidden (`HARAMARA_GOOGLE_WALLET_DEMO`) | Shown on Android |
| Button for the team | `/lealtad/?google-wallet=1` on Android | Same as guests |
| Button in the customer app, for guests | Hidden | Shown on Android |
| Button in the customer app, for the team | Only in the preview build (below) | Same as guests |
| Stamps updating saved passes | Yes | Yes |

Android guests lose nothing while this is pending: the web card is the card,
and it works without any wallet.

## The customer app before approval — the team's preview build

The app shows its Google badge only when `/app/config` reports
`"google_wallet": true`, and in demo mode that stays false. For the team there
is one build of the app that shows the badge regardless — the app's
counterpart of `?google-wallet=1`:

```bash
cd apps/customer
eas build --profile google-wallet-preview --platform android
```

EAS answers with a link (and a QR code) to an `.apk`. Open the link on the
Android phone from step 7 and install it, then open **Lealtad**: the badge is
under the QR. If that phone already has Haramara installed from Google Play,
Android may refuse to install this copy over it, because the two are signed
differently; remove the Play copy first, and expect the phone to start a new
card (the card lives on the device).

The profile (`build.google-wallet-preview` in `apps/customer/eas.json`) is the
`preview` profile — internal distribution, an `.apk` — plus two things: the
variable `EXPO_PUBLIC_GOOGLE_WALLET_PREVIEW=1`, and an update channel of its
own, `google-wallet-preview`.

**Guests never get such a build.** Three things keep it that way:

- **The app ignores the variable outside this one build.** It is honoured only
  in a binary whose update channel is `google-wallet-preview`
  (`GOOGLE_WALLET_PREVIEW` in `apps/customer/src/lib/loyalty.tsx`). A build's
  channel is fixed when the binary is made, and the `production` profile's is
  `production`. So a store build shows no badge even if the variable reached
  it by mistake: set in its profile, saved as a hosted EAS variable, left in a
  `.env` file, or carried by an update published with `eas update`.
- **It is not a store build.** The profile produces an `.apk` that reaches a
  phone only through the link EAS gives whoever ran the build. Store releases
  are made from the `production` profile, which does not set the variable.
- **Nothing else sets it.** No `.env` file is committed, and no other profile
  has it. Off is the default: a build that never heard of the variable behaves
  exactly as before.

What the switch does not do: it does not make a pass saveable. In demo mode
only the Issuer account's own users and its test accounts can save one,
whatever build they hold. It does nothing on an iPhone. And with the server's
constants missing the badge still shows, but a tap ends in the app's "No
pudimos preparar tu pase" line.

For development the same switch works from a developer's own machine —
`EXPO_PUBLIC_GOOGLE_WALLET_PREVIEW=1 npx expo start` — a development session
being the only other place it is honoured.

The channel name is written twice, in `eas.json` and in `loyalty.tsx`; if one
changes without the other the preview build simply shows no badge. Once Google
approves and `HARAMARA_GOOGLE_WALLET_DEMO` is removed (step 9), every build
shows the badge and this one has no further use.

## How it behaves

- **Android only.** The web card shows the button when the browser reports
  Android; iPhones (and Safari on a Mac) keep the Apple button; other devices
  get neither.
- **The customer app offers it too, on Android.** The Lealtad tab of the Expo
  app shows the same Google badge under the QR when `/app/config` reports
  `"google_wallet": true`, asks the same route for the save link and hands it
  to the phone (`apps/customer/src/components/google-wallet-action.tsx`; the
  artwork is the app's own copy of Google's two files, in
  `apps/customer/assets/wallet/google/`). The badge follows the phone's
  language — Google's English artwork on a phone set to English, the Latin
  American Spanish one otherwise — and the line under it stays in the app's
  Spanish. **While `HARAMARA_GOOGLE_WALLET_DEMO` is set the app shows guests
  no button**; the team's way in is a separate preview build, not a link (see
  [The customer app before approval](#the-customer-app-before-approval--the-teams-preview-build)).
  On iPhone the app is unchanged.
- **The button is Google's.** `assets/wallet/google/add-to-google-wallet-es-419.svg`
  and `…-en-US.svg` are Google's files, byte for byte, from
  https://developers.google.com/wallet/retail/loyalty-cards/resources/brand-guidelines
  (the condensed badge — the one-line button is wider than a phone at Google's
  48dp minimum height). Its brand guidelines forbid redrawing, recolouring or
  re-wording it, so it is the one object on the site that does not follow
  DESIGN.md. Google's Latin American artwork names the product "Billetera de
  Google"; the Spanish copy next to it therefore does not name it at all. If
  Google updates the artwork, replace the files — never edit them.
- **What the pass shows.** With no goal set: the stamp count and how to use
  the card — no reward line, no rewards counter, nothing promised. With a goal:
  progress toward it (`3/8`), rewards ready to claim, and the owner's reward
  text when one is written. Spanish by default, English on English phones.
- **The QR is the card link** (`…/lealtad/#card=<token>`), like the web card's,
  so any phone camera opens it. The Apple pass still carries the bare token;
  every endpoint accepts both.
- **Updates are silent.** A stamp rewrites the pass; no lock-screen
  notification is requested — the same as the Apple pass.
- **Notices notify.** A notice sent from wp-admin → Tarjetas y avisos → Avisos
  (`Loyalty\Notices`, plugin 1.5.0) is added to each saved pass with
  `loyaltyobject.addmessage` as a `TEXT_AND_NOTIFY` message: text on the
  pass's details screen and an Android notification, in Spanish with the
  English pair when the owner writes one. Google allows three notifying
  messages per pass in 24 hours and refuses the fourth; a refused one still
  reaches the pass, silently, at the next stamp, because the object itself
  carries the notice in force as a plain `TEXT` message. It has to: every
  stamp REPLACES the object, and a replace without it would take the notice
  off the pass. While the integration has no credentials none of this makes a
  call. See [docs/apple-wallet.md](apple-wallet.md#phase-3-plugin-150-avisos)
  for how notices work overall. A notice to groups of cards (plugin 1.10.0,
  [Phase 5](apple-wallet.md#phase-5-plugin-1100-avisos-a-grupos-de-tarjetas))
  is added only to the saved passes of the cards in each group
  (`message_audience()`), the same limit the Apple side applies.
- **A stamp never waits on Google.** The update runs after the bar's screen
  has its answer. If Google is down the stamp still counts; the pass catches
  up on the next stamp or the next tap on the button.
- **"Pases en Google Wallet"** in wp-admin counts cards whose pass was created
  at Google — when the button is tapped, before the guest confirms. It is an
  upper bound.
- **Anyone holding a card's save link can save that card**
  (`MULTIPLE_HOLDERS`). The card link on the web is already a bearer link, and
  locking the pass to the first Google account would strand a guest who
  changes accounts.

## Diagnosis by error code

Shown by the route, and in wp-admin → Lealtad → Estado:

- `haramara_google_wallet_not_configured` (503) — a constant is missing, or
  the Issuer ID is not all digits. Re-check step 6.
- `haramara_google_wallet_key_unreadable` (503) — wrong path or permissions;
  also check the PHP-FPM pool's **`open_basedir`** (it may exclude
  `/home/haramara/private`).
- `haramara_google_wallet_key_invalid` (503) — the file is not a
  service-account key (an OAuth *client* file is a common mix-up), or its
  private key does not parse.
- `haramara_google_wallet_unavailable` (503) — the PHP build has no openssl.
- `haramara_google_wallet_api_failed` (502) — Google refused or could not be
  reached. Estado's "Último error de Google Wallet" line carries Google's own
  message. The usual causes: the service account was not invited as a
  Developer (step 5), the Google Wallet API is not enabled in the Cloud
  project (step 3), or the Issuer ID belongs to a different account.
- `haramara_google_wallet_sign_failed` (500) — the key stopped signing between
  the config check and the request; replace the key file.

## What was and was not verified

Verified locally (WordPress Playground, a throwaway RSA key, and a stand-in
that answers `oauth2.googleapis.com` and `walletobjects.googleapis.com` from
inside the test site):

- Unconfigured: `google_wallet: false`, 503 for a valid card, 403 for a forged
  one, and no outbound call on a stamp.
- Configured: token grant → class created → object created → save link; both
  JWTs (the OAuth assertion and the save link) verify as RS256 against the
  key's public half; the link is ~730 characters (Google's safe limit: 1800).
- The class and object bodies contain only fields and enum values present in
  Google's discovery document (revision 20261218), with every field the schema
  marks required.
- A stamp, redeem and undo rewrite the object; a goal set and then removed
  leaves no reward line behind; a Google outage returns 502 to the guest,
  never blocks a stamp, and is healed by the next write; a pass deleted at
  Google is noticed and no longer chased; a bad or missing key file turns the
  feature off with the right code.
- Demo mode hides the flag while the route and the preview link keep working.
- The button on an emulated Android phone, in both languages, and its absence
  on desktop.

**Not verified — needs the real account:** that Google accepts these bodies and
this save link; that it answers "not found" (404) and "already exists" (409)
the way the create-or-update logic expects; how the pass actually looks; how
fast an update reaches the phone; whether Android hands the link to the Google
Wallet app or opens it in the browser.

The notice path (1.5.0) was checked the same way and no further: against the
stand-in, a broadcast and a one-card notice each made one `addMessage` call
per saved pass with the shape in Google's reference (`{"message": {id, header,
body, localizedBody, messageType}}`), a new pass was created already carrying
the notice in force, and a stamp afterwards left exactly that notice on the
object as `TEXT`. **Not verified:** that Google accepts the message, that the
phone is notified, what Google answers past the three-a-day limit, and that a
`TEXT` copy of a message already announced is not announced again.

The customer app's button was checked the same way, and no further: its
states (one request however many taps, the wait, the failure line, a link
that is not Google's refused, a server that never answers given up on after
30 s) against a stand-in for the API in the app's web preview, and both badge
files in an Android export of the bundle, byte for byte Google's. **It has
not run on an Android phone**, so how the badge draws there and what Android
does with the save link are still to be seen on the first build that shows
it — the team's preview build, in step 7.

The preview switch was checked where it lives, in the bundle. An Android
export made without the variable compiles it to a constant `false`: nothing is
left in a normal build to switch on. One made with it reduces to a single
comparison of the binary's update channel with `google-wallet-preview`. Run
for real in the app's web preview with the server's flag off: a development
session with the variable set shows the badge, and a release bundle made with
the variable but without that channel does not. EAS resolves the profile as
written (internal distribution, `.apk`, its own channel, the one variable) and
the `production` profile as before. One thing seen on the way: on the same
machine the bundler's cache carried the "on" value into a later export made
without the variable — which is why the app does not trust the variable
alone. **No build was made on the `google-wallet-preview` profile**, so the
one case that needs a real binary — the badge appearing in that build — has
not been seen.

## Follow-ups (not built)

- **A notification on each stamp.** Google supports it
  (`notifyPreference: NOTIFY_ON_UPDATE` on the update; it applies to
  `loyaltyPoints.balance`), capped at three per pass per day. Left out so both
  wallets behave alike and a busy day cannot trip the cap.
- **Notices past Google's limit.** A fourth notifying message in 24 hours is
  refused; today it is counted as failed and shows up at the next stamp. If
  the owner sends that often, retry it as `TEXT` at once.
