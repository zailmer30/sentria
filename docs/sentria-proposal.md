# Proposal: Sentria for [CLIENT NAME]

**Paperless legislative sessions and a single legislative record**
Prepared for [CLIENT NAME], [Sangguniang Panlalawigan / Panlungsod / Bayan]
Prepared by [VENDOR / ORGANIZATION NAME]
Date: [PROPOSAL DATE]
Valid through: [VALIDITY DATE]

---

## 1. Executive Summary

[CLIENT NAME] can run a session, keep the official record, and publish what the public is entitled to see from one system, instead of stitching paper packets, roll books, vote sheets, and separate files together after the hall has adjourned.

Sentria is an AI-assisted paperless legislative session and Legislative Management Information System (LMIS) built for a single Philippine local government legislative body. It covers the path from document submission through secretariat review, committee work, agenda, floor deliberation, voting, minutes, archive, and public publication. Members read and vote from tablets on the floor. The secretariat runs the session from one desk. The presiding officer advances the agenda, rules on motions, and decides whether to proceed. The public sees only what has been published.

The system is built so that people stay accountable for the acts that matter. Sentria computes a quorum indicator; the presiding officer decides whether to proceed. Ballots are recorded; a person declares the result. AI may draft minutes; the secretariat reviews them and a person approves them. Unpublished records do not appear on the public portal.

This proposal covers configuration for [CLIENT NAME], deployment, role-based training, a supervised pilot session, and handover. Pricing, start date, and duration are set out below as items to confirm. No compliance certification is claimed. Electronic voting is off as a legally binding mode unless [CLIENT NAME] adopts a rule that turns it on, and the floor states that fact.

---

## 2. Problem Statement / Opportunity

A legislative sitting produces an official record that has to survive the session: the agenda, attendance, motions, votes, minutes, and the measures that become ordinances and resolutions. In most sanggunian offices that record is still assembled by hand.

Typical friction, which this proposal treats as the working problem unless [CLIENT NAME] describes a different one:

- Agenda packets are printed, revised, and carried into the hall. Members work from paper that may not match the copy at the rostrum.
- Roll call, motions, and vote tallies are written down under time pressure, then retyped into minutes.
- Committee referrals, reports, and the plenary record live in separate folders. Staff reconstruct the history of a measure when someone asks for it.
- Minutes are drafted after the fact from notes and memory. Debate is hard to recover once the hall is empty.
- The public receives ordinances and resolutions late, or only on request, because publication is a separate clerical step.
- If a network drop or a disputed tally occurs, there is no single append-only trail that shows who did what, in what order.

The opportunity is a session the body can run in the system it will later archive: one agenda, one ballot per member per round, minutes a person approves, and a portal that shows only published records. [CLIENT NAME]’s specific volumes — sessions per month, seated members, standing committees, and current tools — are marked below and should be confirmed before scope is locked.

---

## 3. Proposed Solution

Sentria replaces the paper packet, the manual tally sheet, and the disconnected handoff between documents, minutes, and publication. It does not replace the sanggunian’s judgment.

**On the floor.** Board members use a tablet-first view: the agenda, the measure under deliberation, motions, and a ballot of Yes, No, Abstain, or Inhibit. Private notes stay with the member. If the network drops, the session-floor app keeps the cached agenda and queues ballots locally; they sync when the connection returns, once each. The hall display shows the measure, then the tally. Real-time updates cover agenda, attendance, motions, and voting while the network is up. Tallies pause while offline; the cached agenda remains readable.

**At the desk.** The secretariat registers documents, builds and orders the agenda, records attendance, opens and closes voting when directed, and runs minutes and publication. The presiding officer advances the agenda, suspends, resumes, or adjourns, rules on motions, and reads the quorum indicator. The system computes the count. The officer decides whether to proceed. Legal and technical reviewers work on form, consistency, and the audit log. They do not vote or control the session.

**The record.** Documents move through a guarded workflow from submission to archive and public publication. Ordinances and resolutions stay linked to their documents. Committee referrals and reports have their own states. Sessions move from draft agenda through the sitting, minutes review, finalization, and archive. Invalid transitions are refused and logged. Every audit entry stores a hash of its content and of the previous entry, so tampering is detectable. Ballots are append-only: one vote per member, per item, per round, with update and delete blocked in the application and in the database.

**AI, kept in its lane.** When enabled, Sentria can draft minutes after adjournment, answer questions over documents the caller is allowed to see, compare measures, and support a live transcript. Official vote numbers come from the ballots, not from audio. AI cannot vote, declare quorum, finalize minutes, or publish. Every AI surface is labeled so a reader can tell a machine draft from an approved record. AI is off until [CLIENT NAME] chooses a provider and the data protection officer accepts how text and audio are processed.

**The public.** Published ordinances, resolutions, minutes, and the session schedule appear on a portal. Anything not published is not listed and is not distinguishable from a page that does not exist.

**What this is not.** Sentria is not certified against the Data Privacy Act (RA 10173), e-document rules, or electronic-voting statutes. Electronic voting is for deliberation support unless the organization turns binding mode on, and the interface says so. The product serves one legislative body, not a multi-tenant service shared across LGUs.

---

## 4. Scope of Work and Deliverables

| Workstream | Included | Outcome for [CLIENT NAME] |
| --- | --- | --- |
| Organization setup | Name, short name, locality, session types, confidentiality labels | The system speaks as this sanggunian, not a demo province |
| Roles and access | Eight roles: administrator, secretariat, presiding officer, board member, committee chair, committee member, legal/technical reviewer, public user | Each person sees the work of their seat, and nothing they are not allowed to see |
| Records workflow | Documents, versions, committees, referrals, reports, ordinances, resolutions, agenda, attendance, motions, voting, minutes, publication | One path from filing to archive and portal |
| Session floor | Member tablets, secretariat console, presiding use, hall display, offline ballot queue for the floor | A sitting can proceed from the benches and the desk |
| Public portal | Published records and schedule only | Constituents see the official published set |
| Audit and recovery | Hash-chained audit log, backup and restore procedures, administrator monitoring | Staff can show what happened and recover from a documented backup |
| AI (optional) | Provider setup, labeled drafts, citation-bound Q&A, transcription path | Faster drafting, with a person still approving the record |
| Language | English and Filipino interface | Staff and members can work in either language |
| Handover | Role manuals, administrator runbook, validation checklist for ICT, legal, records, and the data protection officer | The office can operate and review the system without the implementer in the room |

**In scope for this engagement**

- Deploy Sentria for a single body: [CLIENT NAME].
- Configure organization identity, roles, and an initial committee list supplied by the secretariat.
- Load a pilot corpus of [NUMBER] real, non-confidential measures agreed in writing. Confidential material stays out of the pilot until the DPO signs off.
- Train secretariat, presiding officer, members, committee chairs, legal review, and the administrator. Public-portal use needs no account.
- Run one supervised sitting (regular or special, as the body prefers) and one minutes cycle through human approval.
- Deliver backup, restore, and disaster-recovery steps sized to [CLIENT NAME]’s hosting choice.
- Walk ICT, legal, records, and the DPO through the validation checklist. The checklist is a review tool. It is not a certification.

**Out of scope unless added by written change**

- Multi-LGU or multi-tenant hosting.
- A legal opinion that electronic votes are binding, or a claim of RA 10173 or e-document certification.
- Qualified digital signatures (configuration stub only in the product today).
- Chamber microphone hardware, mixer installation, and per-seat audio wiring. Transcription quality depends on that hardware and on the speech-to-text provider [CLIENT NAME] approves.
- Building the missing user-and-role administration screens. Accounts and permissions can be provisioned by the implementer for go-live; self-service user administration in the interface is a later change if required.
- Translation beyond English and Filipino.
- Custom ordinance drafting, legal research, or staffing the secretariat.

---

## 5. Implementation Plan and Timeline

Dates below are a working sequence. Replace the brackets after [CLIENT NAME] confirms a start.

| Phase | When | What happens | Milestone |
| --- | --- | --- | --- |
| 0. Decision | [START DATE] | Confirm body, hosting, AI on or off, and whether electronic voting stays advisory | Signed acceptance of this proposal |
| 1. Discover | Weeks 1–2 | Secretariat walkthrough of current filing, agenda, minutes, and publication; confirm member count, committees, and languages used on the floor | Fit notes and a pilot document list |
| 2. Deploy | Weeks 2–4 | Install on [HOSTING: LGU data center / government cloud / agreed host], PostgreSQL, backups, TLS, administrator account, organization name | Staging URL the secretariat can log into |
| 3. Configure | Weeks 4–6 | Roles, committees, confidentiality, portal branding from the organization’s configured name, English/Filipino check | Staff complete a scripted session on staging with sample measures |
| 4. Train | Weeks 6–7 | Separate sessions for secretariat, presiding officer, members (tablet), legal review, administrator | Each role completes its manual’s core tasks |
| 5. Pilot sitting | Week 8 | One supervised session in the chamber or a rehearsal room with the hall display and tablets | Adjournment produces a draft minutes record a person can edit |
| 6. Minutes and portal | Weeks 8–9 | Secretariat review, approval, and a publication decision on measures the body agrees to release | Approved minutes; portal shows only what was marked published |
| 7. Handover | Week 10 | Backup restore drill, checklist review with ICT, legal, records, and DPO, open-issue list | Acceptance, or a written punch list with owners |

**Assumptions.** [CLIENT NAME] names a secretariat lead and an ICT counterpart within five working days of signing. Tablets for seated members and a hall display are available before the pilot, or the pilot is a rehearsal without the public in the gallery. Network in the chamber is tested in week 6, including one deliberate disconnect so the floor queue is seen working. AI and live transcription start only after the DPO accepts the provider and the audio path.

---

## 6. Pricing / Investment

License, hosting, and implementation fees are still open. AI is not a flat license. It is a monthly usage bill at the provider’s published list price. The figures below are those list prices, turned into a month under a stated planning load. They are not a measured invoice for [CLIENT NAME].

| Component | What it covers | Amount |
| --- | --- | --- |
| Implementation | Discovery, deployment, configuration, training, pilot sitting, handover | [IMPLEMENTATION FEE] |
| Software | License or subscription for one legislative body for [TERM] | [LICENSE FEE] |
| Hosting and operations | Servers, database, backups, monitoring for [TERM], if [VENDOR NAME] operates them | [HOSTING FEE or “Client-hosted”] |
| AI models | Chat, embeddings, and transcription, billed monthly on use. See the table below. | About **₱49.39** in a planning month; about **₱153.93** in a heavy month |
| Annual support | Updates, incident response within [RESPONSE WINDOW], refresher training | [ANNUAL SUPPORT FEE] |

### AI models — monthly cost

Sentria stays on the legislative workflow with AI off. When AI is turned on, production uses three paid models. The database stores 1,536-dimension vectors, so the embedding model has to be one that can emit that size. Speech-to-text is a separate provider from chat. Provider list prices were read on **9 December 2026** and converted at the Bangko Sentral ng Pilipinas rate of **₱64.138 per US$1** on that date, before tax. Monthly amounts are the dollar figures times 64.138, rounded to the nearest centavo. A rounded unit price times hours can differ by a few centavos from the monthly column. Providers invoice in US dollars. Sources are listed under the table.

| Model | What it does in Sentria | List price | Planning month | Heavy month |
| --- | --- | --- | --- | --- |
| OpenAI `gpt-4o-mini` | Minutes drafts, session assistant, cited Q&A, compare, consistency | ₱9.62 / 1M input tokens; ₱38.48 / 1M output tokens | ₱17.96 | ₱70.55 |
| OpenAI `text-embedding-3-small` | Embeddings for search and grounded answers | ₱1.28 / 1M tokens | ₱0.64 | ₱1.28 |
| Groq `whisper-large-v3-turbo` | Chamber and uploaded-audio transcription | ₱2.57 / audio hour | ₱30.79 | ₱82.10 |
| **Monthly total, recommended set** | | | **₱49.39** | **₱153.93** |

**Planning month (₱49.39).** Four sessions. Twelve hours of transcribed floor audio (three hours each). Chat use of 1.26 million input tokens and 144,000 output tokens, made up of four minutes drafts (160,000 in / 24,000 out), 100 Ask AI or assistant questions (800,000 in / 70,000 out), and an allowance for compare, consistency, and summaries (300,000 in / 50,000 out). That chat line is ₱17.96. New or revised text embedded in the month is ₱0.64. Transcription is ₱30.79.

**Heavy month (₱153.93).** Eight sessions and four times the planning-month chat tokens (₱70.55). Thirty-two hours of audio is ₱82.10. One million tokens embedded is ₱1.28.

**What to encumber.** Actual use should land near the planning month for a body that sits about weekly. Groq bills a minimum of 10 seconds on each audio request, so a stream of very short utterances can cost more than the raw hours above. A monthly ceiling of **₱641.38** covers the heavy month several times over, including that minimum and ordinary retries, and is the amount to set aside. The provider bills usage. Unused ceiling is not a fee.

**Charged once, not every month.** Embeddings are created when a document is filed or changed. Re-embedding the whole archive is not part of the monthly run. Each additional 1 million tokens of backfile costs ₱1.28 at the list price above.

**Optional models, same planning month of 12 audio hours.** Use one speech provider, not all of them.

| Model | When it is used | List price | 12-hour month |
| --- | --- | --- | --- |
| Groq `whisper-large-v3` | Same role as Turbo, when accuracy matters more than price | ₱7.12 / audio hour | ₱85.30 |
| OpenAI Whisper | Code default if transcription is pointed at OpenAI instead of Groq | ₱0.38 / audio minute | ₱277.08 |
| ElevenLabs `scribe_v2` | Cloud transcription when Filipino or Cebuano quality requires it. Needs DPO acceptance. Keyterm prompting is off unless enabled, and adds ₱3.21 / hour. | ₱12.83 / audio hour (batch). Realtime is ₱14.11 / hour. | ₱153.93 batch, or ₱169.32 realtime |

**No model invoice.** Tesseract OCR runs on the server. Local Qwen3-ASR (`Qwen/Qwen3-ASR-1.7B`) can take the first hop in the transcription failover chain. Neither has an API price. A free chat route has no monthly model fee and no service commitment, so it is not the priced production choice.

**Suggested commercial shape.** A fixed implementation fee, a one-year license for a single body, and a separate annual support agreement. AI is pass-through at the list prices above, plus [HANDLING PERCENT or “no markup”], and is not spent until [CLIENT NAME] approves it. Tablets, the hall display, and microphones are separate. Travel to [LOCALITY] for the pilot sitting is [INCLUDED / BILLED AT COST].

**Payment schedule to confirm.** [PERCENT] on signing, [PERCENT] at staging acceptance, [PERCENT] at pilot adjournment, [PERCENT] at handover. Support is invoiced annually in advance. AI is invoiced monthly in arrears against provider usage, capped at the ₱641.38 ceiling unless [CLIENT NAME] raises it in writing.

This draft does not include taxes, which [CLIENT NAME]’s procurement rules will determine.

List prices, read 9 December 2026, converted at the BSP rate of ₱64.138 per US$1 ([bsp.gov.ph daily peso per US dollar](https://www.bsp.gov.ph/statistics/external/day99_data.aspx)):

- OpenAI chat, embeddings, and Whisper: [developers.openai.com/api/docs/pricing](https://developers.openai.com/api/docs/pricing)
- Groq Whisper: [console.groq.com/docs/speech-to-text](https://console.groq.com/docs/speech-to-text)
- ElevenLabs Scribe v2: [elevenlabs.io/pricing/api](https://elevenlabs.io/pricing/api)

---

## 7. Expected Results and ROI

No time-saved percentage, cost reduction, or adoption rate is claimed. Those figures do not exist for [CLIENT NAME] until a baseline is counted. What the engagement is built to produce:

- **One sitting, end to end in the system.** Agenda, attendance, motions, ballots, adjournment, and a minutes draft exist as records, not as a stack of paper to be retyped.
- **A ballot trail.** Each member’s choice is stored once per round and cannot be edited in place. A disputed tally can be read from the votes, not reconstructed from memory.
- **Minutes a person owns.** The draft is labeled as AI-generated when AI produced it. Approval is a human step. Tallies in the minutes follow the ballots.
- **A public set that matches the publication decision.** Residents can open what was published. They cannot infer unpublished measures from error pages.
- **An audit trail the office can verify.** Staff can walk the hash chain and show the sequence of session, vote, minutes, and publication events.
- **A chamber that tolerates a network fault on the floor.** Members can still read the cached agenda and cast a ballot that syncs later. This is limited to the session floor, and it is best-effort if a login expires during a long outage.

**How to measure ROI after go-live,** using [CLIENT NAME]’s own baseline:

| Measure | Baseline to capture in discovery | After [REVIEW PERIOD] |
| --- | --- | --- |
| Staff hours from adjournment to approved minutes | [BASELINE HOURS] | Compare like-for-like sessions |
| Reprint count for a typical agenda packet | [BASELINE] | Compare paper issued per sitting |
| Days from approval of a measure to public availability | [BASELINE DAYS] | Compare published items only |
| Vote disputes resolved from the ballot record | Qualitative today | Whether the votes table answered the question |
| Sessions completed in Sentria without falling back to paper tallies | 0 | Count of sittings |

Savings, if any, belong to the secretariat’s time and to paper and reprinting. They should be calculated from the baseline above, not assumed in this proposal. Member time on the floor is not expected to shrink; the gain is a clearer record and fewer reconstruction tasks after adjournment.

---

## 8. Risks and Mitigation

| Risk | Why it matters | Mitigation |
| --- | --- | --- |
| Treating the software as legal compliance | A deploy does not certify RA 10173, e-documents, or electronic voting | Checklist review with ICT, legal, records, and the DPO before production. Binding votes stay off until counsel and the body adopt a rule. Floor copy states the advisory default. |
| AI treated as the official minutes or the vote | A draft can be wrong; audio is not the ballot | AI cannot finalize, publish, vote, or declare quorum. Tallies come from ballots. Staff training uses the labeled draft and a side-by-side check. |
| Chamber network or power loss | A sitting cannot wait on a reconnect | Pilot includes a disconnect test. Floor cache and queued ballots cover the session view only. Secretariat keeps the paper fallback [CLIENT NAME] already uses until the punch list is closed. |
| Speech-to-text quality | Overlapping speech on a single mix is one unassigned chunk; Cebuano recognition is weaker than English and Tagalog on typical providers | Phase 1 can ship without live transcription. If it is in scope, the DPO approves the provider, the secretariat assigns speakers, and low-confidence lines are edited by a person. |
| Confidential measures in a pilot or in a model prompt | Leakage is a records and privacy failure | Pilot corpus is non-confidential and listed in writing. Retrieval is filtered by confidentiality and grants inside the query. AI stays off until that review is done. |
| User administration screens are not in the product | ICT may expect self-service user CRUD on day one | Implementer provisions accounts for go-live and documents the gap. A change order covers full user and role screens if the office requires them. |
| Single-body design | The product does not host several LGUs in one tenant | This proposal is for [CLIENT NAME] only. A second body is a separate deployment. |
| Adoption on the bench | Members under time pressure will revert to paper if the tablet path is unclear | Tablet training before the pilot, one action visible at a time, bilingual UI, and a secretariat operator in the hall for the first sitting. |

---

## 9. About Us / Why Us

[VENDOR NAME] proposes to implement Sentria for [CLIENT NAME]. [ONE PARAGRAPH: who the vendor is, relevant LGU or legislative work, and who will be on site. Do not add client names or results that are not on file.]

Sentria is already a complete session and records system for one body, not a slideware outline. The workflow, permissions, ballot rules, audit chain, offline floor, minutes path, and public portal exist in the product and are documented, including the limits in section 8. Role manuals cover the administrator, secretariat, presiding officer, board member, committee chair, committee member, and the public user.

The distinction that matters in a legislative hall:

- The record is the product. Provenance, version, state, and authorship stay visible because the artifact is an official record that outlasts the software.
- The human decides and the system shows the evidence. Quorum, declarations, minutes approval, legal reading, and publication stay with officers and staff.
- AI output is visibly separate from the approved record.
- The floor is built for a dim chamber and a tablet on the bench, in English and Filipino.
- Integrity controls are structural: hash-chained audit entries, append-only ballots, permission-checked state changes, and a portal that does not reveal unpublished items.

[VENDOR NAME] will not claim a case study, a time-saved figure, or a certification the product does not have.

---

## 10. Next Steps and Call to Action

1. [DECISION-MAKER NAME AND TITLE] confirms this proposal is the version that should go to [CEO / board / sanggunian / department head].
2. Secretariat and ICT complete the missing items listed after this proposal, especially hosting, member count, and whether phase 1 includes AI.
3. [VENDOR NAME] issues a quotation that replaces every fee placeholder, valid for [QUOTATION VALIDITY].
4. A 90-minute working session with the secretariat walks one past agenda through the staging flow so the body can see the record, not only the description.
5. On written acceptance, phase 0 starts on [START DATE].

To proceed, reply to [CONTACT NAME] at [EMAIL] and [PHONE] with the completed placeholders, or propose a date for the working session. No procurement step is started until [CLIENT NAME] says so in writing.

---

## Details still needed

These were not supplied with the request. Nothing in the proposal invents them.

**Client**

- [CLIENT NAME], exact body (Sangguniang Panlalawigan, Panlungsod, or Bayan), and locality
- Main challenge in their words, if it differs from section 2
- Seated member count, standing committees, sessions per month, and current tools (paper, another LMIS, shared drives)
- Decision-makers and who must sign
- Baseline figures for section 7, if a numeric ROI is required later

**Commercial and schedule**

- [VENDOR / ORGANIZATION NAME], contact person, email, phone
- [PROPOSAL DATE] and validity date
- [START DATE], and whether the 10-week sequence fits the calendar
- Implementation, license, hosting, and annual support amounts. AI list prices and the planning-month total are already in section 6. Confirm sessions per month and hours of floor audio if that total should be recalculated.
- Payment percentages, tax treatment, travel rule, and whether AI is billed at cost or with a handling markup
- Hosting choice and who operates backups

**Scope choices**

- AI and live transcription in phase 1, or records-only until the DPO review
- Whether electronic voting remains advisory
- Pilot document count and a named secretariat lead plus ICT counterpart
- Chamber devices already owned (tablets, hall display, microphones)

**About the vendor**

- The short “who we are” paragraph and any real, attributable experience you are willing to name
