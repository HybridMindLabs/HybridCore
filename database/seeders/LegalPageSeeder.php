<?php

namespace Database\Seeders;

use App\Models\LegalPage;
use Illuminate\Database\Seeder;

class LegalPageSeeder extends Seeder
{
    public function run(): void
    {
        $pages = $this->pages();

        foreach ($pages as $i => $page) {
            LegalPage::updateOrCreate(
                ['slug' => $page['slug']],
                array_merge($page, ['sort_order' => $i, 'is_system' => true])
            );
        }
    }

    /** @return array<int, array<string, string>> */
    private function pages(): array
    {
        return [
            [
                'slug' => 'terms',
                'title' => 'Terms of Service',
                'subtitle' => null,
                'content_updated_at' => now()->format('Y-m-d'),
                'content' => $this->terms(),
            ],
            [
                'slug' => 'privacy',
                'title' => 'Privacy Policy',
                'subtitle' => null,
                'content_updated_at' => now()->format('Y-m-d'),
                'content' => $this->privacy(),
            ],
            [
                'slug' => 'cookies',
                'title' => 'Cookie Policy',
                'subtitle' => null,
                'content_updated_at' => now()->format('Y-m-d'),
                'content' => $this->cookies(),
            ],
            [
                'slug' => 'refunds',
                'title' => 'Refund Policy',
                'subtitle' => null,
                'content_updated_at' => now()->format('Y-m-d'),
                'content' => $this->refunds(),
            ],
            [
                'slug' => 'dmca',
                'title' => 'DMCA',
                'subtitle' => null,
                'content_updated_at' => now()->format('Y-m-d'),
                'content' => $this->dmca(),
            ],
        ];
    }

    public function terms(): string
    {
        return <<<'MD'
## 1. Who we are

This site is run by **{business_name}** ({business_address}). Company number: {business_registration}. VAT number: {business_vat}. You can reach us at {business_email}, {business_phone} or through the [contact page]({contact_url}).

## 2. Accepting these terms

By creating an account, posting, or buying something on {site_name} you agree to these Terms. If you do not agree, do not use the site.

## 3. Who can use the site

You must be at least **14 years old** to create an account. If you are younger than the age of digital consent in your country, you need a parent's or guardian's permission.

## 4. Your account

- Keep your password safe. You are responsible for what happens under your account.
- Tell us straight away if someone else gets into your account.
- We can suspend or close accounts that break these Terms or the [server rules](/rules).

## 5. What you must not do

- Post content that is illegal, abusive, threatening or harassing.
- Try to get into other accounts or systems.
- Send spam or malware.
- Pretend to be another player or a member of staff.

## 6. What you post

You keep the rights to what you post. You let us show it on the site and in the game servers it relates to, for as long as it stays up. We may remove content that breaks these Terms.

## 7. Purchases

Items in the shop are digital in-game perks. Prices are shown before you pay and include any taxes we are required to charge. What happens when you pay, how delivery works and when you can get your money back is set out in the [Refund Policy](/legal/refunds).

## 8. Our responsibility

We try to keep the site and the game servers running, but we cannot promise they will always be available or free of errors. Nothing in these Terms takes away rights you have as a consumer under the law of the country you live in.

## 9. Changes

We may change these Terms. When the change matters, we will tell registered users before it takes effect. The date at the top of this page shows the latest version.

## 10. Contact

Questions about these Terms: {business_email} or the [contact page]({contact_url}).
MD;
    }

    public function privacy(): string
    {
        return <<<'MD'
## 1. Who is responsible for your data

**{business_name}**, {business_address}, company number {business_registration}, is the controller of your personal data on {site_name}. Contact: {business_email}.

## 2. What we collect and why

| What | Why | Legal basis |
|------|-----|-------------|
| Account: name, username, email, password (stored only as a hash) | To run your account and sign you in | Contract |
| Profile details you choose to add, and what you post (forum, comments, reviews, messages) | To show them to other members | Contract |
| Sign-in through Steam or Discord: the account ID and name those services send us | To link that account to yours | Contract |
| In-game identity you enter at checkout (nickname or Steam ID) | To deliver what you bought to the right player | Contract |
| Orders and payments: what you bought, amount, date, the payment provider's reference | To deliver the order, handle refunds and keep the records the law requires | Contract, legal obligation |
| Messages sent through the contact form, with your IP address | To answer you and to stop abuse | Legitimate interest |
| Security data: IP address, browser and device, sign-in history, actions by staff | To protect accounts and the site | Legitimate interest |
| Visit statistics: pages viewed, device type, country, and a scrambled form of your IP address that cannot be turned back | To see how the site is used | Legitimate interest |
| Emails you choose to receive (digests, notifications) | To send them | Consent, which you can withdraw in your email settings |

We do **not** sell your data and we do not use it for advertising.

## 3. Payments

Payments are handled by the payment provider you choose at checkout (for example Stripe, PayPal or Revolut). They receive your payment details directly; we never see or store your card number. Their own privacy policies apply to what they collect.

## 4. Other services the site uses

- **Hosting and email**: our hosting company stores the site's data, and our email provider sends the emails.
- **Spam protection**: if a form shows a check from Cloudflare Turnstile, hCaptcha or Google reCAPTCHA, that service receives your IP address and browser data to tell people from bots.
- **Steam and Discord**: only if you choose to sign in with them.
- **Embedded videos**: YouTube videos load from youtube-nocookie.com and only send data to YouTube when you press play.
- **Minecraft skins**: when you enter a Minecraft nickname in the shop, your browser loads its avatar from mc-heads.net.
- **Visitor statistics**: if the site uses Plausible or Umami, they count visits without cookies and without storing your IP address.

Some of these companies are outside the European Economic Area. Where that is the case, the transfer is covered by an adequacy decision or the European Commission's standard contractual clauses.

## 5. How long we keep it

- Account and profile data: until you delete your account.
- Posts: until you or a moderator delete them.
- Visit statistics: 90 days.
- Security and staff action logs: 180 days.
- Contact messages: until the matter is closed, at most 2 years.
- Orders, invoices and payment records: as long as accounting and tax law requires (in Bulgaria, 10 years).

## 6. Your rights

You can ask us to show you, correct, export or delete your data, to stop or limit some processing, and to object to processing based on our legitimate interest. You can download or delete your account yourself under Account settings. For anything else, write to {business_email}. We answer within one month.

You can also complain to the data protection authority in your country. In Bulgaria that is the Commission for Personal Data Protection (cpdp.bg).

## 7. Children

The site is not meant for children under 14. If you believe a child has given us data, contact us and we will delete it.

## 8. Cookies

See the [Cookie Policy](/legal/cookies).

## 9. Changes

When we change this policy in a way that matters, we will tell registered users. The date at the top of this page shows the latest version.
MD;
    }

    public function cookies(): string
    {
        return <<<'MD'
## Short version

{site_name} only uses cookies the site needs to work. We do not use advertising or tracking cookies, so we do not ask for cookie consent.

## Cookies

| Cookie | What it does | How long |
|--------|--------------|----------|
| Session cookie (named after the site, ending in `_session`) | Keeps you signed in and remembers your cart | Until you close the browser, or {session_minutes} minutes without activity |
| `XSRF-TOKEN` | Stops other sites from sending forms in your name | Same as the session |
| `remember_web_…` | Keeps you signed in on this device, only if you tick "Remember me" | Up to 400 days, or until you sign out |

## Saved in your browser

The site also saves a few settings in your browser's local storage. They never leave your device:

- light or dark mode, and whether snow or the homepage slider is on;
- the last tab you opened in your account, and drafts of forum posts you are writing;
- announcements you closed, and the player details you entered in the shop.

## Other services

- Spam checks from Cloudflare Turnstile, hCaptcha or Google reCAPTCHA, if a form uses one, may set their own cookie to tell people from bots.
- YouTube videos load without cookies until you press play.
- Payment pages (Stripe, PayPal, Revolut) are on the provider's own site and use their own cookies.

## Managing cookies

You can delete or block cookies in your browser's settings. If you block the session cookie you will not be able to sign in.
MD;
    }

    public function refunds(): string
    {
        return <<<'MD'
## What you are buying

Everything in the shop is a digital in-game perk (for example VIP status, ranks or items) delivered to the player you name at checkout. The price, what is included and how long it lasts are shown on each item before you pay.

## Delivery

After your payment is confirmed, the perk is sent to the game server. If the server is offline at that moment, it is delivered as soon as the server is back. If it has not arrived within 24 hours, contact us and we will deliver it or refund you.

## Your 14-day right of withdrawal

If you live in the EU, you normally have 14 days to cancel a purchase without giving a reason.

For digital perks, this right ends once delivery has started, **but only if** you asked for delivery to start straight away and confirmed that you lose the right to cancel. You do this by ticking the box at checkout. If delivery has not started yet, you can still cancel and get your money back in full.

To cancel, write to {business_email} with your order number. You can use this wording:

> I hereby withdraw from my contract for the following order: [order number], ordered on [date]. Name: [your name]. Date: [today].

We refund you within 14 days, using the same payment method you used.

## When something goes wrong

You are always entitled to a fix or a refund if:

- the perk was never delivered;
- it does not work as described on the item page;
- you were charged twice or charged the wrong amount.

Write to {business_email} or use the [contact page]({contact_url}) with your order number.

## Bans and rule breaks

If your account or player is banned for breaking the [server rules](/rules), perks tied to it stop working. Whether you get any money back in that case depends on the law of your country and the facts of the case; we look at each one individually.

## Who you are buying from

**{business_name}**, {business_address}. Company number: {business_registration}. VAT number: {business_vat}. Email: {business_email}. Phone: {business_phone}.
MD;
    }

    private function dmca(): string
    {
        return <<<'MD'
## Overview

This Digital Millennium Copyright Act (DMCA) Policy explains how we respond to claims of copyright infringement on the Platform. We respect the intellectual property rights of others and expect our users to do the same.

## Reporting Copyright Infringement

If you believe that content available on the Platform infringes your copyright, you may submit a DMCA takedown notice to our designated agent. Your notice must include **all** of the following:

1. **Your signature** — A physical or electronic signature of the copyright owner or a person authorized to act on their behalf.
2. **Identification of the copyrighted work** — A description of the copyrighted work you claim has been infringed.
3. **Identification of the infringing material** — A description of the content you believe infringes your copyright, with enough detail for us to locate it (e.g., URL).
4. **Your contact information** — Your name, address, telephone number, and email address.
5. **Good faith statement** — A statement that you have a good faith belief that use of the material in the manner complained of is not authorized by the copyright owner, its agent, or the law.
6. **Accuracy statement** — A statement that the information in your notice is accurate, and under penalty of perjury, that you are authorized to act on behalf of the copyright owner.

Submit your notice to the site administrators via the contact page or by email.

## Counter-Notice

If you believe content was removed in error, you may submit a counter-notice including:

1. Your physical or electronic signature.
2. Identification of the removed material and its location before removal.
3. A statement under penalty of perjury that you have a good faith belief the material was removed by mistake or misidentification.
4. Your name, address, phone number, email, and consent to jurisdiction.

## Repeat Infringers

We reserve the right to terminate the accounts of users who are determined to be repeat infringers in appropriate circumstances.

## Disclaimer

Nothing in this policy constitutes legal advice. If you are unsure whether content infringes a copyright, consult a qualified attorney.
MD;
    }
}
