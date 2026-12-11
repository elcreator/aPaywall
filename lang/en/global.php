<?php

/**
 * English source messages. The only locale edited by hand; other locales are
 * produced from it by a translator. Level names come from the configuration (`label`).
 */
return [
    'upsell_text' => 'The rest is for :level members.',
    'upsell_text_titled' => '“:title” is for :level members.',
    'upsell_upgrade' => 'Upgrade to :level',
    'upsell_signin' => 'Already a member? Sign in',
    'lock_label' => ':level',
    'lock_restricted' => 'Restricted',
    'ad_label' => 'House ad',

    'tv_caption' => 'Access level',
    'tv_description' => 'Readers below this level see a teaser and an upgrade offer instead of the text.',

    'check_ok' => 'aPaywall: :count levels, lowest first: :levels.',
    'check_failed' => 'aPaywall: the configuration has problems:',
    'tv_synced' => 'aPaywall: TV ":name" (id :id) offers :levels.',
    'bumped' => 'aPaywall: access revision of user :id raised; their next request reloads their groups.',
    'bumped_all' => 'aPaywall: site-wide access revision raised; every reader\'s next request reloads their groups.',
    'check_products' => 'aPaywall: :count products.',
    'level_shown' => 'aPaywall: user :id is at level :level. Sources:',
    'level_given' => 'aPaywall: level :level given to user :id by hand.',
    'level_revoked' => 'aPaywall: the manual level of user :id taken back.',
    'level_synced' => 'aPaywall: level groups of user :id brought in line with their sources.',
    'level_group_missing' => 'aPaywall: EVO user group ":group" of a level the user holds does not exist; create it and sync again.',
    'level_user_missing' => 'aPaywall: there is no web user :id.',
    'level_reason_required' => 'aPaywall: give the reason with --reason.',

    'past_due_banner' => 'Your last payment did not go through. Your :level access continues for now.',
    'past_due_action' => 'Update payment method',

    'downloads_empty' => 'You have no downloads yet.',
    'downloads_pending' => 'Your downloads appear here once the payment is confirmed.',
    'credits_balance' => 'Download credits: :count.',
    'credits_expiry' => 'Unused credits lapse on :date.',
    'credits_get' => 'Get with credit',
    'credits_result_spent' => 'Done: the pack is yours to keep.',
    'credits_result_no_credits' => 'You have no download credits left.',
    'credits_result_already_available' => 'You can already download this pack.',
    'credits_result_not_creditable' => 'This item cannot be had for a credit.',
    'credits_result_unknown_product' => 'This item does not exist.',
    'credits_result_guest' => 'Sign in to use your download credits.',
    'credits_result_expired' => 'The form has expired. Please try again.',
    'credits_result_unavailable' => 'Credits cannot be used right now. Please try again later.',

    // Express consent and acknowledgement of losing the right: LB-EU-DIGITAL-WAIVER, LB-SK-DIGITAL-WAIVER; :days is
    // the period of LB-EU-WITHDRAWAL-14, LB-SK-WITHDRAWAL-14. A changed withdrawal_label needs a new withdrawal.text_version.
    'withdrawal_label' => 'I want access to the digital content right away and acknowledge that I thereby lose my :days-day right of withdrawal.',
    'withdrawal_required' => 'Please confirm that you want the digital content right away and give up the :days-day right of withdrawal.',
    'withdrawal_unavailable' => 'This order cannot be placed right now. Please try again later.',
    'selling_off' => 'Digital content cannot be bought right now. Please remove it from your order.',
    'checkout_sign_in' => 'Please sign in to buy digital content, so that it can be added to your account.',
    'erasure_reviews' => 'aPaywall: waivers and notes kept after an erasure',
    'erasure_review_title' => 'Withdrawal waivers of :count order(s) kept after an erasure',
    'erasure_review_notes_title' => 'Manager notes of :count manual level(s) kept after an erasure',
    'erasure_review_notes' => 'The person had manual levels with free-text notes that may name them: :notes. Check them and remove the person from any copy you keep, then resolve this review; resolving clears the notes from the audit row.',
    'erasure_review_remedy' => 'The waivers of orders :orders no longer carry the user id but stay tied to the person through the order. Delete them from paywall_withdrawal_consents once your retention period for waiver evidence ends, then resolve this review.',
];
