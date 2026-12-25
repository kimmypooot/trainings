<?php

/*
 * Who this deployment belongs to.
 *
 * The public footer used to hard-code the Central Office address on IBP Road,
 * Quezon City, while every other identity string in the app — the JSON-LD in
 * app.blade.php, the og:site_name, the certificate template, AppFooter — said
 * Regional Office VIII. A participant in Eastern Visayas was being handed a
 * Metro Manila address and a Metro Manila trunkline.
 *
 * These live in config rather than in the Vue template because they are a
 * deployment fact, not a design one: the same codebase serving a different
 * regional office should not need a front-end edit to stop lying about where
 * it is. Anything left null is simply not rendered, which is the honest
 * failure mode — no telephone number beats the wrong telephone number.
 */

return [
    'name' => env('OFFICE_NAME', 'Civil Service Commission Regional Office VIII'),
    'short_name' => env('OFFICE_SHORT_NAME', 'CSC RO VIII'),
    'region' => env('OFFICE_REGION', 'Eastern Visayas'),

    /*
     * The same region, as the PSA spells it — and it is a separate setting
     * from `region` above on purpose.
     *
     * `region` is prose: it goes in the footer and on certificates, where
     * "Eastern Visayas" is what a reader wants. This one is matched against
     * `profiles.region`, which holds a canonical PSGC name chosen from
     * PhilippineGeography ("Region VIII (Eastern Visayas)"), and it is what
     * decides whether a participant counts as being served by this office.
     *
     * That decision is the physical-OR rule: a participant who cannot come to
     * the counter may pay a courier to post their official receipt. It used to
     * be `str_contains($region, 'VIII')` written into Profile, so on any other
     * deployment every participant read as an outsider and the whole region
     * was offered postal delivery — silently, with nothing to notice.
     *
     * Must be one of PhilippineGeography::regions() verbatim; `tims:doctor`
     * checks that, because a typo here fails the same silent way.
     */
    'psgc_region' => env('OFFICE_PSGC_REGION', 'Region VIII (Eastern Visayas)'),

    'address' => env('OFFICE_ADDRESS', 'Government Center, Candahug, Palo, Leyte'),

    /*
     * The prefix on a printed certificate number: CERT-2026-00042.
     *
     * This is an office identity string like the rest — but unlike the others
     * it is stored on the row, not just rendered, and it is quoted in
     * correspondence ("certificate 42 of 2026"). Changing it therefore
     * affects certificates issued from that point on and leaves every
     * existing number exactly as it was printed, which is the right way
     * round: an already-issued number must keep matching the paper copy.
     *
     * Deliberately not derived from `region`, which is a place name and not a
     * number, and not from `short_name`, which contains a space and roman
     * numerals that do not belong in a serial. A deployment that wants a
     * region-coded prefix (CSC8 for Region VIII, say) sets it explicitly —
     * the generic default carries no region of its own to be wrong.
     */
    'certificate_prefix' => env('OFFICE_CERTIFICATE_PREFIX', 'CERT'),

    /*
     * Who signs a certificate when the training itself names nobody.
     *
     * `trainings.signatory_name` wins when a run sets it — a training
     * actually presided over by someone else should read that way. This is
     * the office-wide fallback for the common case, where the same person
     * (typically the Director) signs most runs. Left null, the template
     * prints the generic "Authorized Signatory" rather than guessing a name —
     * no signatory beats the wrong one, the same rule every field here
     * follows. `default_signatory_title` is the line beneath the name (a job
     * title, "Director IV" say) and is independent of `short_name`, which is
     * the office's own short name, not a person's title.
     */
    'default_signatory_name' => env('OFFICE_DEFAULT_SIGNATORY_NAME'),
    'default_signatory_title' => env('OFFICE_DEFAULT_SIGNATORY_TITLE'),

    // The HRD chief, who signs a Certification and a Certificate of Appearance.
    'hrd_signatory_name' => env('OFFICE_HRD_SIGNATORY_NAME'),
    'hrd_signatory_title' => env('OFFICE_HRD_SIGNATORY_TITLE'),

    /*
     * Deliberately null by default. The old number was verifiably the wrong
     * office's, and guessing a replacement would repeat the mistake in a way
     * that is harder to notice. Set OFFICE_PHONE in .env for a deployment and
     * the footer row appears; leave it unset and the footer simply omits it.
     */
    'phone' => env('OFFICE_PHONE'),

    /*
     * The Human Resource Division operates TRAINS, so its mailbox is the one a
     * participant should reach for — not a generic address for the office as a
     * whole, which routes a training question through a mail room before it
     * gets to anyone who can answer it.
     *
     * This is the contact shown in the site footer, the accessibility
     * statement, and every email we send, so it has to be a mailbox somebody
     * actually reads.
     */
    'email' => env('OFFICE_EMAIL', 'ro08.hrd@csc.gov.ph'),

    /*
     * Where the masthead logo in outgoing email is fetched from.
     *
     * Email images are pulled by the recipient's mail client — or, in Gmail's
     * case, by Google's image proxy — so a linked one has to sit somewhere the
     * public internet can reach. url('/images/...') used to be the default and
     * was wrong on every host that is not yet public: it resolved to an address
     * no recipient could load, and the seal arrived as a broken image.
     *
     * So this is no longer needed for the logo to appear. Left unset, the seal
     * travels with the message as an inline attachment (App\Support\MailBranding
     * and App\Listeners\EmbedMailLogo), which works on localhost and in
     * production alike. Set it to an absolute, publicly reachable URL only if a
     * deployment would rather serve the mark from a CDN than add ~38KB to every
     * message; the attachment is then skipped.
     */
    'logo_url' => env('MAIL_LOGO_URL'),
];
