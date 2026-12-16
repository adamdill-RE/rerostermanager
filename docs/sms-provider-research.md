# SMS alerts: provider research

Research note for a feature that does not exist yet: text alerts to
committee members. Researched 16 December 2026 against the providers'
own pricing and registration pages where they could be read, and against
third-party summaries where they could not (marked below). Nothing here
is wired into the application. Prices are US list prices and move; the
carrier pass-through fees in particular changed in January 2026 and will
change again.

## 1. Recommendation

**Telnyx, pay-as-you-go, on a local (10DLC) number registered under a
Low Volume Mixed campaign.** Twilio is the fallback if the webhook
problem in §6 matters more than the per-message price.

Why Telnyx: it is the cheapest carrier-grade API that a PHP script can
drive with nothing but `curl` and a bearer token, it has no monthly
minimum, and its carrier fees are passed through at cost. At this
committee's volume the whole year of texting costs less than a hundred
dollars, and the standing cost in the off-season is about **$2.50 a
month**.

Why not the others, in one line each:

- **Twilio** — same registration, same carrier fees, roughly double the
  base rate ($0.0083 vs $0.004 a segment). It has the one thing Telnyx
  lacks for this host: a webhook signature (HMAC-SHA1) that PHP can check
  without the `sodium` extension (§6). Twilio.org's nonprofit programme
  exists but its current credit and discount figures could not be read
  (the support pages refuse automated fetches); the public page promises
  "bonus free units" and "exclusive discounts" and a 2–5 business day
  answer on eligibility, nothing more specific.
- **Plivo** — $0.0077 a segment, number $0.50 a month. Cheaper than
  Twilio, dearer than Telnyx, and its 10DLC fee page could not be read.
- **AWS End User Messaging** — competitive per message, but every call
  must be SigV4-signed, which is a few hundred lines of PHP we would own
  with no SDK. Not worth it for one message type.
- **SimpleTexting, EZTexting, SlickText, TextMagic, ClickSend** — monthly
  plans from roughly $20–$40 and up for a bundle of credits. They are
  built for people who type the message into their dashboard; for an
  application that sends from code they are a plan on top of the same
  carriers. Some offer nonprofit discounts, none beat pay-as-you-go at
  this volume.
- **Email-to-text gateways** (`number@txt.att.net`) — free, and dead.
  AT&T shut its gateway down on 17 June 2025; Verizon is shutting
  `vtext.com` down by 31 March 2027 and warns senders may lose it sooner.
  Not an option.

## 2. What a text costs

Every US A2P text is the provider's rate **plus** a carrier pass-through
fee that depends on the recipient's carrier. The fee is the same whoever
the provider is; it is the base rate that differs.

| Provider | Base, per outbound segment | Local number / month | Source |
| --- | --- | --- | --- |
| Telnyx | **$0.004** (10DLC) · $0.0055 (toll-free) | $1.00 | telnyx.com/pricing/messaging, read 16 Dec 2026 |
| Twilio | $0.0083 (10DLC and toll-free) | $1.15 (toll-free $2.15) | twilio.com/en-us/sms/pricing/us, "current as of November 2026" |
| Plivo | $0.0077 (toll-free $0.0079) | $0.50 (toll-free $1.00) | plivo.com/sms/pricing/us |

Carrier fees, per outbound 10DLC segment, as both Telnyx and Twilio
list them in December 2026 (T-Mobile's rose from $0.0030 to $0.0045 on
29 January 2026):

| Carrier | Fee |
| --- | --- |
| AT&T | $0.0035 |
| T-Mobile | $0.0045 |
| Verizon | $0.0050 |
| Others | $0.0042 (Twilio) · none (Telnyx) |

So one segment to one member lands at roughly **$0.008 on Telnyx** and
**$0.0125 on Twilio**, blended across carriers. Inbound (a STOP, a
reply) costs the same base rate plus a smaller carrier fee.

A **segment** is 160 characters of plain GSM text, or 70 if the message
carries an emoji or a curly quote. An alert longer than that is two
segments and two charges. The app should count segments before it sends.

### What that means for this committee

The roster has 1,838 members with a `CELL PHONE` number (the 116 HOME
and BUSINESS numbers cannot receive a text, and the app already
suppresses `sms:` for them). Call a committee-wide alert **1,840
segments**.

| Scenario | Segments / year | Telnyx | Twilio |
| --- | --- | --- | --- |
| One blast to the whole committee | 1,840 | ~$15 | ~$23 |
| 6 committee-wide blasts a year | 11,000 | ~$90 | ~$140 |
| 12 blasts a year | 22,000 | ~$180 | ~$280 |
| 12 blasts + one team-level reminder a month (~250) | 25,000 | ~$200 | ~$315 |

Add the fixed costs in §3: about $20 once and about $30 a year. A
realistic year on Telnyx is **$100–$250 all in**.

## 3. Fixed costs, the minimum commit, and the off-season

**There is no minimum monthly commitment on any of the three.** Telnyx's
pay-as-you-go plan is a "$0 minimum"; its discounted Growth plan starts
at a $2,000 monthly minimum and is irrelevant here. Twilio's page says
"only pay for what you use, don't get stalled by contracts"; Plivo's
says "cancel anytime". All three are prepaid balances you top up.

What you do pay every month, whether or not anything is sent:

| Item | Telnyx | Twilio | Notes |
| --- | --- | --- | --- |
| Phone number | $1.00 | $1.15 | Released any time; you lose the number |
| 10DLC campaign, Low Volume Mixed | $1.50 | $1.50 | TCR pass-through, same everywhere |
| **Standing cost** | **$2.50 / month** | **$2.65 / month** | ~$30 / year |

One-time, at registration (TCR pass-through, same everywhere):

| Item | Fee |
| --- | --- |
| Brand registration (nonprofit, private, public or government) | $4.50 (was $4.00 before 1 Aug 2025) |
| Campaign vetting | $15.00, non-refundable, charged even if the campaign is rejected |
| Optional external brand vetting | ~$41.50 — **not needed** for a low-volume campaign |

Telnyx bills the campaign fee **three months up front** on registration,
then monthly, so the first bill is $4.50 + $15 + $4.50 = $24 before a
single text.

### Can we downgrade in the off-season?

There is nothing to downgrade *to*: pay-as-you-go is already the floor,
and the floor is the $2.50 above. The question is whether to tear down
the number and the campaign between seasons, and the answer is **no**:

- Releasing the number saves $1 a month and loses the number members
  have replied STOP to, saved, or learnt to recognise. The next season's
  texts come from a stranger.
- Deregistering the campaign saves $1.50 a month and costs $15 to vet
  again plus days-to-weeks of waiting at the start of next season, when
  you want to send.
- Telnyx warns that a campaign with no number assigned for 15+ days may
  be **suspended** to avoid T-Mobile dormancy fines. A dormant but
  registered campaign is the safe state; a half-dismantled one is not.

Keep it running. Thirty dollars a year is the price of being ready in
January.

## 4. 10DLC vs toll-free: which number to register

An A2P sender in the US must register one way or the other. Both are
open to a nonprofit; both are free of a monthly fee on the registration
itself at Twilio and Telnyx except as noted; unregistered traffic on
either is blocked, not merely surcharged.

| | Local number, 10DLC | Toll-free number |
| --- | --- | --- |
| Registration | Brand with The Campaign Registry ($4.50), then a campaign ($15 vetting, $1.50/month) | Toll-free verification, **no fee** |
| Approval | Brand: minutes. Campaign: days, sometimes weeks | Days to weeks; providers quote 3–5 business days up to 2 weeks in busy periods |
| Per message, Telnyx | $0.004 + carrier | $0.0055 + carrier |
| Number, per month | $1.00 Telnyx · $1.15 Twilio | ~$1.00 Telnyx · $2.15 Twilio |
| Throughput (Low Volume Mixed) | T-Mobile capped at 2,000 segments a **day**; AT&T 75 a **minute** | A few messages a second by default |
| Member's phone shows | A Houston (713/281/832) number | An 8xx number |

At 1,840 segments a blast the Low Volume Mixed caps are fine: T-Mobile's
share of one blast is a few hundred, and 1,840 segments at AT&T's 75 a
minute drains in about 25 minutes worst case, so the sender has to
**queue and pace**, not fire 1,840 requests in one page load (which the
30-second `max_execution_time` forbids anyway — §6).

Toll-free trades the campaign fee and vetting away for a slightly higher
per-message rate; the break-even is around 12,000 segments a year, which
is roughly where this committee sits. The decider is softer than money:
a **local number reads as the committee and a toll-free number reads as
a business**, and the toll-free verification form has been tightening
towards 10DLC's requirements anyway (business registration number
required since early 2026; separate Privacy Policy and Terms URLs since
15 September 2026). Register 10DLC; the information is the same either
way.

## 5. The validation we would have to pass

### 5.1 The brand (who is sending)

The Campaign Registry verifies the brand against IRS records, and it is
strict: Telnyx's guidance is that if the legal name, address and EIN do
not match the IRS Form CP-575 **the brand remains permanently
unverified**. Required:

- Legal entity name, exactly as the IRS has it
- **EIN**
- Entity type — `Charity / Non-Profit Organization`
- Business address and phone number
- Website URL (`reshiftmanager.com` is fine; it needs a Privacy Policy and
  a Terms page, see 5.2)

**This is the first question to settle, before any provider is chosen:
under whose EIN does the committee text?** A committee of the Houston
Livestock Show and Rodeo is not itself a legal entity. Either the
committee registers under HLSR's EIN — which means HLSR's name on the
brand, HLSR's address, and HLSR's agreement — or it has a nonprofit
entity of its own with an EIN that matches an IRS record. A brand
registered with a name the IRS does not recognise cannot be fixed later
without re-registering. (A "Sole Proprietor" brand is for an individual
with no EIN, capped at one number and 1,000 segments a day to T-Mobile;
a person on the committee could register one in their own name as a
stop-gap, but every alert would then be legally that person's.)

### 5.2 The campaign (what is sent, and how people agreed to it)

A campaign is one declared use of one brand's numbers. Ours is **Low
Volume Mixed** (notifications plus the occasional reminder, under 2,000
a day to T-Mobile). Do **not** be tempted by the **Charity** use case at
$3 a month: it is for campaigns that solicit donations and requires
501(c)(3) status on the brand, and Telnyx's fee page says plainly "DO
NOT declare a false Use Case to achieve lower charges." The $15 vetting
is manual and non-refundable, and a rejected campaign is vetted again at
$15. The form asks for:

- A description, 40–4,096 characters, of exactly what will be sent and
  to whom ("Operational alerts and compliance reminders to registered
  members of a volunteer committee who opted in through the committee's
  roster application")
- **At least two sample messages** for a mixed use case, each naming the
  sender and carrying opt-out wording
  (`Rodeo Express: Committee dues are due 15 Jan. Pay at … Reply STOP to opt out`)
- The **message flow**: how a member opts in, 40–2,048 characters. This
  is where most rejections happen; it must describe a real, specific
  consent step, not "members agree to receive messages"
- Opt-in keywords and confirmation message; **STOP** keywords and
  message; **HELP** keywords and message (all three must be declared
  "provided" or TCR rejects the campaign)
- **Privacy Policy URL** and **Terms and Conditions URL**, as separate
  pages, each stating that mobile numbers and consent are not shared
  with third parties for marketing
- Whether messages embed links or phone numbers (ours will; declare it,
  and never use a public URL shortener — carriers filter `bit.ly`)

### 5.3 What the application itself has to do

Registration is the carriers' gate. The TCPA and the CTIA guidelines are
the law behind it, and they bind the sender, not the provider:

- **Record consent per member**, with when, how and by whom. Rodeo
  Houston's export carrying a cell number is *not* consent to be texted
  by us. The honest opt-in for this committee is a tick box on the
  member's own screen or a confirmed reply to a one-time invitation,
  stored as a dated row the way `contact_log` stores a call.
- **Honour STOP within seconds and for good.** Both Telnyx and Twilio
  block sends to a number that replied STOP at the platform level; the
  app must still record it, show it on the member card, and never send
  to it again until the member sends START.
- **Identify the sender in every message** and carry opt-out wording at
  least on the first message and periodically after.
- **Quiet hours.** Nothing between 9 pm and 8 am recipient-local, which
  for this roster means Central.
- **One alert is one audited event**, like `email_log`: who sent it, to
  how many, what became of each. An export of 1,840 numbers is PII
  leaving the building; so is an alert to them.

## 6. Wiring it to this application

Both candidate APIs are one HTTPS POST per message, and the server has
`curl`, `openssl`, `hash_hmac()` and `json` (`docs/hosting.md`). No SDK,
no Composer, nothing to build. The shape that fits the codebase:

- **`Rerm\Sms\Sender`** beside `Rerm\Mail\Mailer`, behind the same four
  interlocks (`sms.enabled` false, a `file` transport that writes what
  would have been sent to `var/sms/`, an `allowed_recipients` list, a
  per-request ceiling) plus a fifth: a per-day ceiling, because an SMS
  loop costs money as well as reputation. `app.debug` forces `file`.
  The CI check that fails on deliverable mail defaults covers it too.
- **A queue, not a loop.** 1,840 cURL calls do not fit in 30 seconds and
  must not try. An alert writes 1,840 `sms_queue` rows in one
  transaction; a cron entry (cPanel allows one a minute) drains a batch
  per run, paced under the AT&T limit. The screen shows sent / pending /
  failed from the queue table. No WebSockets, no SSE — a page reload.
- **`sms_log`**, one row per attempt, body **kept** this time (unlike
  `email_log`): an alert's text is the committee's own words, not a
  member's details, and "what did we tell them on 12 January" is the
  question the log exists to answer.
- **Consent and STOP on the member**: `member_sms_consent` (when, how,
  by whom) and `sms_opted_out_at`. Rodeo Houston owns the phone number;
  we own whether we may text it. An import never touches either.
- **Delivery status and inbound STOP** need a webhook the provider can
  POST to, at `/rerm/sms-webhook`, and the request has to be
  authenticated or anybody can mark your members opted out. Here the two
  providers differ, and it is the one technical reason to pick Twilio:
  - **Twilio** signs with **HMAC-SHA1** over the URL and the POST
    fields. `hash_hmac('sha1', …)` and `hash_equals()` — ten lines.
  - **Telnyx** signs with **Ed25519**, and the server has **no `sodium`
    extension**. Checking that signature means vendoring a pure-PHP
    Ed25519 implementation (`sodium_compat` is several thousand lines)
    or not checking it. The honest fallback is to **poll** — fetch each
    queued message's status from the API in the cron run, and read
    opt-outs from Telnyx's opt-out list rather than from inbound
    webhooks — which is polling-only anyway, the way this app already
    works. Or ask the host to enable `ea-php82-php-sodium` alongside
    OPcache (`docs/hosting.md`), which turns the problem off.
- **Phone numbers** go out in E.164 (`+17135550100`). The import keeps
  the display string; `View::contactLinks()` already derives E.164 for
  `tel:` and `sms:`, so the sender reads the same column.

## 7. What is not settled, in the order to settle it

1. **Whose EIN.** Nothing can be registered until this is answered, and
   a wrong answer cannot be corrected without re-registering (§5.1).
2. **Who may send an alert, to whom.** Committee-wide is an Executive
   Officer's power; a team reminder is a Captain's; the capability
   matrix gets a row (`send_alerts`, Scoped) and `ScopedQuery` bounds
   the recipients, like the export.
3. **How a member opts in**, because the campaign form asks and the
   answer has to be true.
4. **Telnyx with polling, or Twilio with webhooks** — about $100 a year
   either way, decided by whether the host will enable `sodium`.
5. Whether to apply to Twilio.org before deciding, since its current
   benefits could only be read second-hand.

## Sources

Read directly on 16 December 2026: Telnyx messaging pricing
(telnyx.com/pricing/messaging), Telnyx "10DLC Fees and Charges"
(support.telnyx.com/en/articles/5634625, fee table dated 22 July 2025),
Telnyx "Register for 10DLC Messaging" (articles/6325731), "How to create
a 10DLC campaign" (articles/6339152), "How to create a 10DLC brand"
(articles/5896911); Twilio US SMS pricing
(twilio.com/en-us/sms/pricing/us, "current as of November 2026");
Plivo US SMS pricing (plivo.com/sms/pricing/us); twilio.org/apply; The
Campaign Registry FAQ (campaignregistry.com/resources); AT&T
(att.com/StopEmail2Text) and Verizon (verizon.com/support/vtext-vzwpix-shutdown)
gateway shutdown notices.

Read second-hand, because the pages refuse automated fetches: Twilio's
A2P 10DLC fee article (support article 1260803965530) and Campaign
Vetting FAQ (11587910480155) via search snippets — $4.50 brand, $15
non-refundable vetting, $1.50 Low Volume Mixed — Twilio's T-Mobile
January 2026 fee notice (44609260499995), Twilio's Toll-Free Verification
Onboarding Guide (13264118705051, the 15 September 2026 URL rule), and
the Low Volume Mixed throughput caps (Telnyx developer docs and
Bandwidth's 10DLC support table). Confirm each in the provider's console
before budgeting.
