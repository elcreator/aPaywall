# Legal basis

Rules and constants this package takes from law, so that a change in the law can be traced to every place that
depends on it: grep the entry ID. An entry marked **unverified** has not been checked against the official text; its
paragraph is not given rather than guessed, and it is listed under the owner questions.

The EU texts were read in the consolidated versions of the Publications Office (the same documents EUR-Lex serves).
The Slovak act was read in the time version on Slov-Lex, whose HTML is informative: the legally binding wording is the
PDF of the Zbierka zákonov. Whether that time version already includes every later amendment was not checked.

These are the package's own policy, not law, and are not listed here: which shop statuses grant or revoke rights
(`orders.paid_statuses`, `orders.revoke_statuses`, `orders.revoke_payment_statuses`), whether a chargeback revokes
(`orders.revoke_on_chargeback`, `orders.dispute_payment_statuses`), that a revoke is final, that a refund leaves
products got with a credit untouched, that a guest cannot buy digital content, the download link lifetime
(`downloads.link_minutes`), credit lapse at `period_end`, how level sources combine and are ordered by revision,
the subscription level mapping (`subscriptions.*`), and which members each minimisation allowlist keeps. What
the waiver record stores (time, `withdrawal.text_version`, period, SKUs) is the package's way to evidence the consent
and acknowledgement below; no provision prescribes those fields.

## LB-EU-WITHDRAWAL-14: 14-day withdrawal period for digital content

- **Jurisdiction:** European Union.
- **Act:** Directive 2011/83/EU of the European Parliament and of the Council of 25 October 2011 on consumer rights.
- **Provision:** Article 9(1) and Article 9(2)(c).
- **Quote:** Art. 9(1): "the consumer shall have a period of 14 days to withdraw from a distance or off-premises
  contract, without giving any reason". Art. 9(2)(c): the period expires 14 days from, "in the case of contracts for
  the supply of [...] digital content which is not supplied on a tangible medium, the day of the conclusion of the
  contract". Article 9(1a) lets Member States extend it to 30 days only for unsolicited visits to the consumer's home
  and excursions, which an online checkout is not.
- **Version relied on:** consolidated text 02011L0083 of 27.09.2026 (003.001), the latest; Article 9 is worded as
  amended by Directive (EU) 2019/2161 (marker M2) and reads the same in the consolidated text of 28.05.2022.
- **Checked:** 2026-12-08.
- **Sources:** https://eur-lex.europa.eu/eli/dir/2011/83/2026-09-27
- **Used in:** `withdrawal.period_days` (config `aPaywall.php`, default 14),
  `Withdrawal\WithdrawalSettings::DEFAULT_PERIOD_DAYS`, the `withdrawal_label` and `withdrawal_required` texts
  (`lang/en/global.php`, `:days`).

## LB-SK-WITHDRAWAL-14: 14-day withdrawal period for digital content (Slovakia)

- **Jurisdiction:** Slovakia.
- **Act:** Zákon č. 108/2024 Z. z. o ochrane spotrebiteľa a o zmene a doplnení niektorých zákonov. It covers
  distance contracts itself: § 55 bod 2 repeals zákon č. 102/2014 Z. z., which no longer applies.
- **Provision:** § 20 ods. 1 písm. a) štvrtý bod.
- **Quote:** "Spotrebiteľ môže odstúpiť od zmluvy uzavretej na diaľku alebo od zmluvy uzavretej mimo prevádzkových
  priestorov obchodníka do a) 14 dní odo dňa [...] 4. uzavretia zmluvy o dodaní digitálneho obsahu, ktorý obchodník
  dodáva inak ako na hmotnom nosiči". Písmeno b) (30 days) applies only to unsolicited visits and sales events.
- **Version relied on:** time version effective from 27.09.2026 (last amended by zákon č. 310/2025 Z. z.); the act is
  effective from 01.07.2024. Písmeno a) reads the same in the first time version (01.07.2024); písmeno b) has been
  reworded since.
- **Checked:** 2026-12-08, on the informative HTML of Slov-Lex.
- **Sources:** https://www.slov-lex.sk/ezbierky/pravne-predpisy/SK/ZZ/2024/108/ (the time version read:
  https://static.slov-lex.sk/static/SK/ZZ/2024/108/20260927.html)
- **Used in:** as LB-EU-WITHDRAWAL-14.

## LB-EU-DIGITAL-WAIVER: no withdrawal once digital content is supplied with consent and acknowledgement

- **Jurisdiction:** European Union.
- **Act:** Directive 2011/83/EU on consumer rights.
- **Provision:** Article 16 first paragraph point (m); Article 14(4)(b).
- **Quote:** Art. 16(m): no right of withdrawal for "contracts for the supply of digital content which is not supplied
  on a tangible medium if the performance has begun and, if the contract places the consumer under an obligation to
  pay, where: (i) the consumer has provided prior express consent to begin the performance during the right of
  withdrawal period; (ii) the consumer has provided acknowledgement that he thereby loses his right of withdrawal; and
  (iii) the trader has provided confirmation in accordance with Article 7(2) or Article 8(7)." Art. 14(4)(b): if any
  of the three is missing, the consumer who withdraws bears no cost for digital content supplied in full or in part.
- **Version relied on:** as LB-EU-WITHDRAWAL-14 (point (m) and Art. 14(4)(b)(i) as amended by Directive (EU)
  2019/2161, marker M2); both read the same in the consolidated text of 28.05.2022.
- **Checked:** 2026-12-08.
- **Sources:** https://eur-lex.europa.eu/eli/dir/2011/83/2026-09-27
- **Used in:** the `withdrawal` config block; `Withdrawal\CheckoutGuard` (the checkbox is required and checked again
  before an order with catalog products is created); `Withdrawal\WaiverField` (the checkbox); the `withdrawal_label`
  and `withdrawal_required` texts (`lang/en/global.php`), which carry the express consent (i) and the acknowledgement
  (ii) in one sentence. Point (iii) is not done by the package (owner question 1).

## LB-SK-DIGITAL-WAIVER: no withdrawal once digital content is supplied with consent and acknowledgement (Slovakia)

- **Jurisdiction:** Slovakia.
- **Act:** Zákon č. 108/2024 Z. z. o ochrane spotrebiteľa a o zmene a doplnení niektorých zákonov.
- **Provision:** § 19 ods. 1 písm. m); § 17 ods. 10 písm. a) druhý bod, písm. b) and písm. c); § 22 ods. 4 písm. b).
- **Quote:** § 19 ods. 1 písm. m): no withdrawal from a contract for "dodanie digitálneho obsahu, ktorý obchodník
  dodáva inak ako na hmotnom nosiči, ak 1. dodávanie digitálneho obsahu začalo a 2. spotrebiteľ udelil výslovný
  súhlas so začatím dodávania digitálneho obsahu pred uplynutím lehoty na odstúpenie od zmluvy, vyhlásil, že bol
  riadne poučený o tom, že vyjadrením súhlasu stráca právo na odstúpenie od zmluvy začatím dodávania digitálneho
  obsahu, a obchodník poskytol spotrebiteľovi potvrdenie podľa § 17 ods. 12 písm. b) alebo ods. 13 písm. b), ak je
  podľa zmluvy spotrebiteľ povinný zaplatiť cenu." § 17 ods. 10: before supply begins the trader must a) "osobitne
  poučiť spotrebiteľa" that the consent loses the right, b) "vyžiadať vyhlásenie spotrebiteľa, že bol poučený" and
  c) "vyžiadať od spotrebiteľa výslovný súhlas". § 22 ods. 4 písm. b): without the consent, the declaration or the
  confirmation the trader cannot charge for digital content supplied.
- **Version relied on:** as LB-SK-WITHDRAWAL-14.
- **Checked:** 2026-12-08, on the informative HTML of Slov-Lex.
- **Sources:** https://www.slov-lex.sk/ezbierky/pravne-predpisy/SK/ZZ/2024/108/ (the time version read:
  https://static.slov-lex.sk/static/SK/ZZ/2024/108/20260927.html)
- **Used in:** as LB-EU-DIGITAL-WAIVER. Whether one checkbox meets the separate instruction and declaration of § 17
  ods. 10 is owner question 2.

## LB-EU-WAIVER-CONFIRMATION: the consent and acknowledgement are confirmed on a durable medium

- **Jurisdiction:** European Union.
- **Act:** Directive 2011/83/EU on consumer rights.
- **Provision:** Article 8(7)(b).
- **Quote:** the confirmation of a distance contract, on a durable medium, shall include "where applicable, the
  confirmation of the consumer's prior express consent and acknowledgment in accordance with point (m) of Article 16."
- **Version relied on:** as LB-EU-WITHDRAWAL-14 (Art. 8(7) carries the marker B, the original text).
- **Checked:** 2026-12-08.
- **Sources:** https://eur-lex.europa.eu/eli/dir/2011/83/2026-09-27
- **Used in:** `withdrawal.text_version` (config `aPaywall.php`); `Withdrawal\CheckoutGuard` (`meta.apaywall.withdrawal`
  on the order); `Withdrawal\Consents` (table `paywall_withdrawal_consents`). The package keeps the record a
  confirmation can be built from; it sends no confirmation itself (owner question 1).

## LB-SK-WAIVER-CONFIRMATION: the consent and declaration are confirmed on a durable medium (Slovakia)

- **Jurisdiction:** Slovakia.
- **Act:** Zákon č. 108/2024 Z. z. o ochrane spotrebiteľa a o zmene a doplnení niektorých zákonov.
- **Provision:** § 17 ods. 12 písm. b).
- **Quote:** "Obchodník je povinný najneskôr pri dodaní produktu alebo pri začatí poskytovania služby doručiť
  spotrebiteľovi potvrdenie o uzavretí zmluvy na diaľku na trvanlivom médiu. Potvrdenie musí obsahovať [...] b)
  potvrdenie o vyhlásení spotrebiteľa podľa odseku 10 písm. b) a potvrdenie o výslovnom súhlase spotrebiteľa podľa
  odseku 10 písm. c) [...], ak ich spotrebiteľ poskytol."
- **Version relied on:** as LB-SK-WITHDRAWAL-14.
- **Checked:** 2026-12-08, on the informative HTML of Slov-Lex.
- **Sources:** https://www.slov-lex.sk/ezbierky/pravne-predpisy/SK/ZZ/2024/108/ (the time version read:
  https://static.slov-lex.sk/static/SK/ZZ/2024/108/20260927.html)
- **Used in:** as LB-EU-WAIVER-CONFIRMATION.

## LB-EU-GDPR-MINIMISATION: data minimisation

- **Jurisdiction:** European Union.
- **Act:** Regulation (EU) 2016/679 of the European Parliament and of the Council of 27 April 2016 (General Data
  Protection Regulation).
- **Provision:** Article 5(1)(c).
- **Quote:** personal data shall be "adequate, relevant and limited to what is necessary in relation to the purposes
  for which they are processed ('data minimisation')".
- **Version relied on:** the text published in OJ L 119, 4.5.2016; corrigenda not checked.
- **Checked:** 2026-12-08.
- **Sources:** https://eur-lex.europa.eu/eli/reg/2016/679/oj
- **Used in:** `Integration\Afina\EntitlementSubscriber::MINIMISATION`, `Credits\AllowanceContract::MINIMISATION` and
  `Subscriptions\MembershipContract::MINIMISATION`, the allowlists the aFina consumers install so that amounts, provider
  data, contacts and order lines never reach aPaywall; `Mcp\Operations`, whose tools name a user by id and show the
  e-mail only masked. The principle is the law; which members each list keeps and how the e-mail is masked is the
  package's choice.

## Owner questions

1. Article 16(m)(iii) and Article 8(7)(b) of the directive, and § 19 ods. 1 písm. m) with § 17 ods. 12 písm. b) of
   zákon č. 108/2024 Z. z., need the trader to confirm the consent and acknowledgement on a durable medium, at the
   latest when supply begins. aPaywall stores the record but sends nothing, and it grants downloads as soon as the
   order is paid. Is the sCommerce order e-mail expected to carry that confirmation (and should the package offer a
   placeholder for it), or should aPaywall send it? Without it the waiver does not take effect and, by Art. 14(4)(b)
   and § 22 ods. 4 písm. b), a consumer who withdraws pays nothing for what was downloaded.
2. § 17 ods. 10 asks the trader to instruct the consumer separately ("osobitne poučiť"), to obtain a declaration that
   the consumer was instructed, and to obtain express consent. The checkout shows one checkbox whose sentence holds
   both the consent and the acknowledgement. Is one checkbox enough, or should the instruction and the declaration be
   separate (which would change the text and need a `text_version` bump)?
3. Article 11a of the directive (inserted by Directive (EU) 2023/2673, marker M3) and § 20a of zákon č. 108/2024 Z. z.
   require a withdrawal function ("withdraw from contract here") for distance contracts concluded through an online
   interface. Slov-Lex dates the Slovak time version with it from 19.06.2026; the directive's own application date
   was not read. It concerns the shop (sCommerce), not aPaywall, and is not implemented here; does the
   owner want it tracked in another card?
4. No retention period is set for the rows of `paywall_withdrawal_consents` (they hold the user id). GDPR Art. 5(1)(e)
   limits storage to what is necessary; how long must a waiver be kept as evidence (for example the limitation period
   for consumer claims), and should the package delete or anonymise older rows? Which provision sets that period was
   not checked.
5. `withdrawal.period_days` is configurable, although both acts fix 14 days for an online sale of digital content (30
   days apply only to unsolicited visits and sales events). Should the package refuse a value below 14?
