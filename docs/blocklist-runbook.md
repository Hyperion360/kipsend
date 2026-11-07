# Blocklist Runbook

Use this when Kipsend tells you the server address is on a blocklist. It is written for you, or for a coding-agent session you start by hand to help. Nothing here runs on a schedule, and nothing here calls a paid service. A session starts when the owner starts it and ends when the owner is done.

## What the Alert Means

A blocklist is a public list of addresses that mail servers distrust. Kipsend asks each list once a day whether our sending address is on it, and hourly once a listing exists. When a list says yes, you get an email and a push message with the list name, the reason the list gave, and where to ask for removal.

Being listed does not always mean we did something wrong. It does mean some receivers will refuse or junk our mail until the listing clears. Asking for removal before fixing the cause usually gets us listed again, and some lists punish repeat requests.

## Confirm the Listing Independently

Do not trust one tool. Check from outside Kipsend first.

1. Read what Kipsend last saw: `bin/kipsend blocklist:status`
2. Ask every list again right now and record the answers: `bin/kipsend blocklist:check` (exit code 1 means at least one list still lists us)
3. Look the address up on the list operator's own lookup page (the link in the alert). Their page is the authority.
4. A list that answers "unknown" or "refused the query" is not a listing. Spamhaus refuses queries from public resolvers; that needs the DQS key or your own resolver, not a removal request.

If the lists disagree with Kipsend, stop and note it. A listing that only Kipsend sees is a bug on our side.

## Diagnose First

Work through these before any removal request. Write the findings in the log (template at the end).

- **Which mail caused it.** Open Messages in the dashboard and look at the hours before the listing started (`first seen listed` in `blocklist:status`). Note which API key and which sending domain sent the most.
- **Bounce and complaint rates.** The daily summary and the Domains screen show them. A hard bounce rate above 5 percent, or complaints above 0.1 percent, points at a bad list or a missing opt-in.
- **Spam traps.** Mail to addresses that never signed up is how traps get hit. Ask where the recipient list for the suspect key came from.
- **A compromised key.** Look for a key with a sudden jump in volume, new recipient domains, or content you did not expect. If in doubt, ask the owner to revoke that key and issue a new one.
- **Reverse DNS and HELO.** Run `bin/kipsend server:check`. The reverse name of the server address must match the HELO name, and forward DNS must point back at the address.
- **SPF, DKIM, DMARC.** Run `bin/kipsend domain:check <domain>` for each sending domain.
- **Open relay.** Postfix must refuse to relay for strangers. From a machine outside the server, try to send through it to an outside address with no login; it must be refused.
- **The list's own reason code.** Kipsend prints the reason the list gave. Spamhaus codes separate spam sources (SBL), infected machines (XBL) and ranges that should not send directly (PBL). Each needs a different fix.
- **Other signals.** Check Gmail and Microsoft readings in the daily summary under Reputation signals. A listing plus a LOW Gmail reputation or a RED Microsoft verdict means the cause is real and recent.

Do not ask for removal until you can say, in one or two plain sentences, what happened and what you changed.

## Per-List Procedures

List pages change. Read the page you land on before acting, and treat its current wording as the authority over this section.

### Spamhaus (zen, via the DQS key)

- **PBL** (answers 127.0.0.10 and 127.0.0.11): the range is not meant to send mail directly. A listing can be removed on the lookup page by the address holder, but if the range is a residential or dynamic range, the real fix is a proper sending host. Check with the hosting provider.
- **XBL and CSS** (127.0.0.3 and 127.0.0.4): self-service removal on the lookup page at check.spamhaus.org once the cause is fixed. These often clear on their own after the exploit or spam stops.
- **SBL** (127.0.0.2): handled by a ticket with a reference number. It is not an instant form. Expect a human to read it.
- **DROP** (127.0.0.9): a hijacked or criminal range. Contact the hosting provider; we cannot fix it ourselves.

Repeat requests without a fix make things worse. Ask once.

### Barracuda (b.barracudacentral.org)

Self-service web form on the removal request page, which asks for contact details and the address. The request is reviewed; removal usually follows within a day or two if the address is not sending spam. A CAPTCHA or email confirmation is likely.

### SpamCop (bl.spamcop.net)

No removal form. Listings come from user reports and expire by themselves, usually within a day or so after reports stop. The fix is to stop whatever drew the reports, then wait. Do not pay for anything.

### DroneBL (dnsbl.dronebl.org)

Lookup and self-service removal on their lookup page. The reason code names the problem (open proxy, brute force, infected router and similar), so fix that machine behavior first. If the address belongs to a hosting provider, the provider may need to confirm.

### Passive Spam Block List (psbl.surriel.com)

Self-service removal on psbl.org once the cause is fixed. Listings from this list also expire on their own if no more spam is seen. Waiting is a fair choice for a first listing.

### Any Other Zone

If a list is not above, decide which of the three kinds it is: **wait for expiry** (no form exists), **self-service form** (free, one page), or **ticket or paid** (stop, tell the owner; we never pay to be delisted without a clear yes).

## What a Coding Agent May Do

A coding-agent session may:

- Run read-only diagnosis: `bin/kipsend blocklist:status`, `blocklist:check`, `server:check`, `domain:check`, read the Messages and Domains screens, read the daily summary, read logs.
- Draft the plain-language explanation for a removal form from the diagnosis.
- Fill in a free, self-service removal form with the owner's contact details that the owner has given in this session.
- Re-run the check later and update the log.

## What a Coding Agent Must Stop For

Stop, tell the owner what is on screen, and wait for the owner to finish the step, whenever the page asks for:

- a CAPTCHA or any "prove you are human" step
- a login, an account creation, or a one-time code
- a payment, a card, a donation, or a paid tier of any kind
- any legal attestation or signed statement ("I certify", terms of service that bind the owner, an agreement on the owner's behalf)
- anything irreversible or that changes DNS, firewall, mail server settings, API keys or the domain list (pausing or rotating a key included): propose the change and let the owner approve it
- a request to contact a person or send mail from the owner's address

Also stop if the diagnosis found no cause. Say so plainly; do not invent one for the form.

## Re-Check

After a request goes in, wait for the list's stated time, then run:

    bin/kipsend blocklist:check

Kipsend also re-checks listed zones every hour and emails when a list clears. Mark the case closed only after the check shows `clear` for the zone, and keep watching for a day: a relisting means the cause is still there.

## Log Template

Copy this into a note for each case. Keep it with your own records, not in the repository.

    Blocklist case
    Started:            (date, time, UTC)
    List and answer:    (zone, return code, reason shown)
    First seen listed:  (from blocklist:status)
    Confirmed on the operator's own lookup page: yes / no
    Likely cause:       (key, domain, message type, or "none found")
    Evidence:           (bounce rate, complaint rate, trap suspicion, server:check result)
    Fix made:           (what changed, who approved it)
    Action on the list: (form filed / ticket opened / waiting for expiry) at (time)
    Stopped for owner:  (CAPTCHA / login / payment / attestation / none)
    Re-check results:   (time and result of each blocklist:check)
    Closed:             (date, time, zone shows clear)
