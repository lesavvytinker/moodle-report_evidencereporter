# Evidence Reporter (report_evidencereporter)

A Report Builder data source that lists **every piece of competency evidence** in Moodle, one row per item, with the learner, competency, course, activity, a link to the evidence, the rating, the assessor, the date and the gradebook feedback.

Supports Moodle 4.5 (LTS), 5.1 and 5.2. Tested in CI on PostgreSQL and MariaDB. Licensed under the GNU GPL v3 or later.

## Install

1. Copy the `evidencereporter` folder into `report/` (on Moodle 5.1+ that is `public/report/`).
2. Visit *Site administration → Notifications* to finish the install.
3. Competencies must be enabled (*Site administration → Competencies → Competencies settings*), and so must custom reports (*Site administration → General → Advanced features*).

## Use

*Site administration → Reports → Report builder → Custom reports → New report*, then choose the source **Competency evidence**. Leave "Include default setup" ticked to get the standard layout.

Default columns: Learner, Competency, Course, Date logged, Evidence type, Activity, Evidence link, Activity grade, Rating given, Current rating, Assessor, Feedback, Feedback release status.

**Rating given vs current rating.** An activity completion and the competency being marked complete are separate events, so they appear as separate rows. *Rating given* is the rating set by that row's event (often blank for activity evidence). *Current rating* is where the learner stands on the competency now, and shows on every row.

**One row per piece of evidence.** To hide the outcome rows (competency completed by a rule or by course completion), add the condition *Evidence type* → *Is not equal to* → *Competency completed*.

Also available: evidence description, assessor note, activity type, plain-text evidence URL (for exports), competency ID number/description/framework, and all standard user and course columns.

Default filters: learner, competency, framework, course, activity type, date logged.

## Unit results for a student management system

The **Unit results for SMS** report source gives one row per learner, unit and course: the result to import into a
student management system (SMS). Create a custom report on it (*Report builder → New report → Unit results for SMS*).

Default columns: learner ID number, last name, first name, qualification code, unit code, unit name, course short
name, start date, end date, outcome code, outcome and rated by. Also available: result date, RPL course, and all
standard user, course and competency columns.

| Outcome | AVETMISS 8 | VET Information Standard (status, reason, assessment type) | When |
|---|---|---|---|
| Credit transfer | 60 | Concluded, Credit transfer applied, Not applicable | Recorded on the **Credit transfer** page (rated proficient, with a credit transfer record) |
| RPL granted | 51 | Concluded, Successful completion, Recognition of prior learning | Rated proficient in an RPL course |
| RPL not granted | 52 | Concluded, Unsuccessful completion, Recognition of prior learning | Rated not proficient in an RPL course |
| Competency achieved | 20 | Concluded, Successful completion, Standard | Rated proficient |
| Competency not achieved | 30 | Concluded, Unsuccessful completion, Standard | Rated not proficient |
| Withdrawn | 40 | Concluded, Formal withdrawal (Cancelled, Not applicable if they never started) | Not rated, enrolment or account suspended |
| Continuing | 70 | Commenced, Not applicable (Registered if they haven't been into the course yet) | Not rated yet |

**Reporting standard** (setting): *AVETMISS 8 outcome codes*, *VET Information Standard* or *My own codes*. It's a
switch: what the columns contain changes in every report, download and scheduled report, and new reports get the
columns that suit the standard. With the VET Information Standard, set **VET Information Standard from** to the date
your state training authority gives you; results dated before it keep their AVETMISS codes for your final AVETMISS
submission.

**Student activity date** (VET Information Standard): the date the learner entered their status. Concluded: the
result date (for a withdrawal, when the enrolment was suspended). Cancelled: when it was suspended. Commenced: the
enrolment's start date. Registered: when they were enrolled. "Commenced" means the unit is rated or the learner has
been into the course.

Check the status reasons against the VET Information Standard's student status transitions before relying on them for
submission: they follow its published values, but the RTO's SMS validates the final submission.

Only with the **Australian VET profile** (for the site or any framework): the SMS settings, and the outcome code, RPL
course and VET Information Standard columns. The other columns are available on any site.

- **Units only:** the rows are each framework's units (as the marking page sees them). Ratings of elements and
  criteria aren't results in an SMS.
- **Ratings come from the course:** the unit's rating in that course (*Course competencies → rate*), with the date
  and person of the latest rating. A learner can have a row in more than one course for the same unit (for example a
  delivery course and an RPL course).
- **Qualification code:** the ID number of the competency above the unit (the qualification, when the framework has
  it at the top), or else the framework's ID number.
- **Dates:** start date is the course start date; end date is the result date once rated, or the course end date
  until then. The SMS usually holds each enrolment's own dates, so use these as a check.
- **RPL courses:** any course with an assignment using RPL evidence submissions, plus any course whose short name
  contains the text in *RPL courses* (for example "RPL").
- **Settings** (*Student management system (SMS) export*): the reporting standard and transition date, your own
  codes (with *My own codes*, such as C and NYC), the date format (05/03/2027, 2027-03-05, 05032027 or 05-03-2027), and
  RPL courses.
- **Match the SMS's import template** by renaming each column in the report (the pencil beside its heading). The new
  names are used in downloads (CSV, Excel and the rest) and in scheduled reports, so one report can be set up per SMS.
- Row access is the same as the Competency evidence source.

## Quarterly reporting: Unit status changes

The VET Information Standard reports each change in a learner's status, with the date they entered it, at least
quarterly. With the Australian VET profile, Evidence Reporter keeps a **status change log** for each learner, unit and
course:

| Change | Logged when | Student activity date |
|---|---|---|
| Registered | The learner is enrolled in the course | When they were enrolled |
| Commenced | They first go into the course | The enrolment's start date |
| Concluded, Successful or Unsuccessful completion | The unit is rated in the course (each rating) | The rating |
| Concluded, Formal withdrawal | The enrolment is suspended after they commenced (unit not concluded) | The suspension |
| Cancelled | The enrolment is suspended before they commenced | The suspension |

Subject assessment type is Recognition of prior learning in RPL courses, otherwise Standard. A background task fills in
the log from what's already in Moodle (enrolments, course visits, ratings, suspended enrolments) when the plugin is
installed or upgraded; it's safe to run again. Suspend enrolments rather than deleting them, so withdrawals are logged.

The **Unit status changes** report source lists the log: learner, qualification code, unit, course, student status,
status reason, subject assessment type, student activity date and when the change was recorded.

**A quarterly report that runs itself:**

1. Create a report on *Unit status changes* and rename the columns to match your SMS's import template.
2. Set the condition **Recorded in quarter** to **Last quarter**. Filtering on when a change was *recorded* sends each
   change exactly once: a result entered on 2 April for an assessment in March goes in the next quarter's report rather
   than being missed.
3. Add four schedules (*Schedules → New schedule*), each recurring **annually**, starting 1 January, 1 April, 1 July and
   1 October, sending Excel or CSV to your compliance team. (Moodle's schedules have no quarterly option; four yearly
   ones do the same.)

*Unit results for SMS* has a **Result date in quarter** filter too, for a quarterly list of results rather than changes.

## Evidence pack

**Download evidence pack (ZIP)** on the evidence summary builds one ZIP per learner and framework, ready to hand to an auditor or keep for the retention period:

| In the pack | Contents |
|---|---|
| `01 Competency evidence summary.pdf` | The summary: overview, every competency, evidence, attempts and a sign-off block |
| `02 Assessments/<course> - <activity>/Attempt N/` | An attempt record PDF for every assessed attempt (failed attempts included). Assignments: submitted files, online text, feedback files and annotated PDFs. Quizzes: every question with the learner's answer, mark, right answer and all feedback, including marker comments |
| `02 Assessments/<course> - <activity>/Change history.pdf` | Every change to the learner's grade and feedback for the assessment, and the competency evidence log for its units, with changes after sign-off flagged (see *Change history*) |
| `03 Prior learning/<evidence>/` | Evidence of prior learning details (PDF) and its files |
| `index.html` | Opens offline in any browser: the learner, what the pack covers, a *Start here* link to the summary, assessments grouped by unit or criterion, and every file by folder with its SHA-256 checksum. Relative links only, no outside assets |
| `README.txt`, `manifest.csv` | What the pack is, who generated it and when, and every file's size and SHA-256 checksum |

The pack follows the **Include feedback** checkbox and the same access and release rules as the report, so it never holds more than the person downloading it could see in Moodle. Images inside question text and feedback aren't carried into the PDFs. Downloads are logged as *Evidence pack downloaded*.

## Bulk evidence downloads

*Site administration → Reports → Bulk evidence downloads* builds evidence for a whole group at once:

1. Choose **Learners from**: a learning plan template (everyone with a plan from it), a cohort, a course (everyone actively enrolled who can be rated on competencies; optionally just one **group**, or every group in a **grouping**: choose the course, then **Show groups**), or a course category (every course in it, with its subcategories unless you untick that), e.g. a whole qualification.
2. Choose what to cover: **Learning plans** (the default: each learner's active plans, or their latest plan; for learners without one, the units they have evidence in) a competency framework, or one unit (listed under its framework). Then choose **Evidence summaries** (one PDF per learner) or **Evidence packs** (one ZIP per learner, as above). Tick or untick **Include feedback**, and any **Redact** options.
3. Press **Build download**. It's built in the background, and you get a notification with the link when it's ready.

The download contains one file per learner, `index.csv` (every learner and whether they were included) and `README.txt`. It's built **as you**, so only learners whose evidence you can see are included; the rest are listed as skipped. Up to 200 learners per download: a bigger request (up to 5,000) is split into numbered parts, e.g. `... - part 2 of 4.zip`. The learner list is taken when you press the button and divided up then, sorted by name, so the parts never overlap or miss anyone even if enrolments change while they're built; each part's README says which learners it holds (e.g. learners 201 to 400 of 700). Finished downloads stay on the page (and in your own file area, which no one else can open) for 7 days, then a scheduled task deletes them.

Needs the capability `report/evidencereporter:bulkdownload` (given to Manager by default). Moodle's background tasks (cron) must be running.

## Validation sampling

*Site administration → Reports → Validation sampling* draws a random sample of **judgements** (one learner's result in one unit, in one course) for validation, moderation or an auditor, and records how it was drawn.

1. **Where from:** a course, or a course category (with subcategories). **Units:** all units of the frameworks used there, one framework, or one unit. A unit's judgement includes ratings of anything below it.
2. **Which judgements:** judged between two dates, by result (any, proficient, not yet proficient) and by marks. A learner's mark is their average percentage across the unit's linked activities with a grade: choose high (80%+), middle (65–79%), borderline (50–64%), low (below 50%) or a custom range.
3. **How many:** a sample size (up to 200), spread evenly across assessors, results, mark bands or courses (or purely random). Tick **That many from each group** for, say, 3 per assessor. A group with too few judgements gives what it has; the rest goes to the others.

Each sample is saved with its filters, the size of the eligible population, a **draw code** and a population check. The same filters and draw code against the same judgements always draw the same sample, so you can show an auditor the sample was random and repeat it. Enter an earlier draw code under *Show more…* to repeat a draw.

**Swaps:** if a sampled judgement can't be used (the learner withdrew, the assessor is on the validation panel), press **Swap** and give a reason. It stays on the sample, marked as swapped out with your reason, and a replacement is drawn from the same group (or any group, if that one has run out). Replacements are drawn from the draw code too.

**Build the evidence:** summaries or packs, with feedback and redaction options as for bulk downloads, but one file per sampled judgement covering that unit. The download also has:

- **Sample register.csv:** every judgement, swaps included, with learner, unit, course, assessor, result, mark, date judged, group, how it was selected, status, its file, and blank **Validator findings** and **Judgement confirmed?** columns.
- **Sampling record.txt:** who drew the sample and when, the filters, the population, the draw code and every swap with its reason.
- **Validation records/** (tick *Include validation records*, on by default): the validation report (PDF) of each validation made from this sample, draft or finalised; the latest finalised validation of each sampled unit from other samples (their learners hidden); and the latest finalised pre-use review of each assessment tool for those units. **Validation records.csv** lists them with what each covers, its status, when it was finalised and whether its fingerprint still matches. Validators are named with their credentials, even when staff names are redacted.

Uses the same capability as bulk downloads.

## Validation log

*Site administration → Reports → Validation log* records a validation made from a validation sample (see *Validation
sampling*), from start to sign-off:

1. **Start** a validation from a sample. Its judgements (other than any swapped out) are what the validators review.
2. **Validators:** someone on this site (their assessor credentials are copied in from their profile) or from outside
   (name, organisation and credentials). Tick their involvement (designed, delivered or assessed, from outside the
   RTO). Someone on this site makes their own **independence declaration** in *My validations*, before they confirm;
   for someone from outside, tick it when they've given you theirs.
3. **Judgements:** for each sampled judgement, open the evidence and record *Agree*, *Agree, with notes* or
   *Disagree* (with a reason), plus an overall summary.
4. **Findings:** strengths, and improvements with the action agreed, who's responsible and when it's due.
5. **Finalise:** once there's a validator, every validator has declared, every judgement is judged, every
   disagreement has a reason and every improvement has an action and an owner. The validation is signed off and
   locked, with a SHA-256 fingerprint of its content shown on the page: *matches the content*, or a warning if
   anything changed since. Actions can still be closed (with what was done) after finalising.

**Independence warnings** show when a validator assessed any of the sampled judgements, can edit a course in the
sample (so may have designed its assessment), or declared they designed or delivered the training, and when every
validator was involved. The Standards don't allow the person who designed or delivered training or assessment to
decide the outcome alone.

### Pre-use reviews

The same page records the **review of an assessment tool before learners use it** (Outcome Standard 1.3). Under
*Start a pre-use review of a tool*, choose the course, then the tool (any activity Evidence Reporter reads evidence
from). Add reviewers as for a validation; a reviewer who can edit the tool's course, or declared they designed it, is
flagged.

Then answer eight checks, each Yes, No or Not applicable with notes: validity, sufficiency, authenticity, currency,
reliability, fairness, flexibility and the unit's assessment conditions. Beside each check are **this tool's facts**,
so the review is about the tool rather than a generic checklist:

| Check | Facts shown |
|---|---|
| Validity | Competencies the tool is linked to; for each unit, how many criteria the tool and the course cover; unit criteria nothing in the course covers |
| Sufficiency | Criteria only this tool covers in the course; pass mark |
| Authenticity | Submission statement required; submission types |
| Currency | Tool version; last review (tool details); when the activity last changed |
| Reliability | Assessor instructions; the assessor guide's list of what's missing; marking workflow |
| Fairness | Reasonable adjustment guidance; whether RA and LLN are recorded for each learner |
| Flexibility | Attempts allowed; resources |
| Assessment conditions | Conditions and resources (tool details) |

Every No needs a reason; record the fix as an improvement with an owner. Finalising keeps the facts as they were and
the version reviewed, inside the fingerprint. If the tool's version (tool details) later changes, the review shows
*Tool changed since review*, in the list and on the review.

Evidence summaries and packs list the **assessment tools** behind the evidence, each with its version and its latest
finalised pre-use review (date, reviewers, version reviewed), *No pre-use review recorded*, or a note that a newer
version hasn't been reviewed. Switch the section off under *Summary sections* if you don't use pre-use reviews.

### Validation schedule

*Site administration → Reports → Validation schedule* is the master validation schedule for a qualification category:
one row per unit delivered in its courses (subcategories included).

| Column | What it shows |
|---|---|
| Last validated | Date of the latest finalised validation (after assessment) whose sample had the unit, and how many sampled judgements the validators disagreed with |
| Assessment tools | The unit's tools in the category, how many have no current pre-use review, and how many are new or changed (tool details) since the last validation |
| Not satisfactory | Results below the pass mark at those tools in the last 12 months, as a percentage of results |
| Risk | The manager's rating (High, Medium, Low) and why; every rating is kept, the latest counts |
| Next due | 1, 2 or 5 years after the last validation for high, medium or low risk (*Validation schedule* settings; at most 5, also for units not rated), with Never validated, Overdue, Due soon (90 days) or On schedule |

The data comes first so the rating rests on it. Rows are ordered worst first. Download the schedule in any format
(CSV, Excel, ODS, PDF and so on) to file it or send it on.

### Validation report

*Download report (PDF)* on a validation or pre-use review gives one document with the whole record: what was
validated (the sample and its draw code, or the tool and version reviewed), the validators (credentials, involvement,
declarations), any independence warnings, each sampled judgement or each check with the tool facts as kept, the
summary, findings and actions (with what was done), and the sign-off with the full fingerprint and whether it still
matches. A draft is marked as not signed off. For validations after assessment, *Download with learner names hidden*
shows sampled learners as Learner 1, 2 and so on.

Evidence packs add each assessment's latest signed-off pre-use review to its folder (*Pre-use reviews in evidence
packs*, on by default). Validations after assessment aren't put in learners' packs, as they name other learners.

Needs `report/evidencereporter:validate` (managers by default) at site level.

## Continuous improvement register

*Site administration → Reports → Continuous improvement register* (Outcome Standard 4.4) brings every improvement
together:

- **Raised in the register:** from learner feedback (use *Raise an improvement* beside an assessment on the Assessment
  feedback report), complaints and appeals, industry and employers, trainers and staff, internal audits or anything
  else. Each has what was found, the action, who's responsible, the due date, and the assessment or course it's about.
- **From the validation log:** improvements agreed in validations and pre-use reviews appear automatically (linked to
  the validation), so they're only recorded once. Closing one here closes it in the validation log.

Close each improvement with what was done, then come back and record **whether it worked** (Yes, No or Too early to
tell) and how you know, for example later feedback results or the next validation. The filters show what's open,
overdue, closed but not yet reviewed, and closed. Download the register in any format for management review.

Needs `report/evidencereporter:improvements` (managers by default) at site level.

## Learner progress

The **Learner progress** report source (*Report builder → New report → Learner progress*) gives one row per learner and course (learners being users with a gradebook role, in courses that deliver units): units achieved against units in the course, the share of the enrolment period gone by, last evidence, last visit, and a **progress status** for following up:

| Status | Meaning |
|---|---|
| Overdue | Past the enrolment's end date (or the course's) with units not yet achieved |
| Not started | No evidence and no visit since enrolling, for longer than the inactive period |
| Inactive | No new evidence or visit for the inactive period (default 30 days) |
| Behind | Units achieved trail the time gone by by at least 25 percentage points (setting) |
| On track | None of the above |
| Complete | Every unit achieved |

Filter by category and status, and schedule it to email support staff each week. The inactive period and how far behind counts are in the plugin's settings under *Learner progress*. Dates come from the enrolment, else the course's start and end dates.

## Mapping matrix

**Mapping matrix** (course navigation, for course builders and assessors) shows, for each unit the course delivers, every element and criterion down the side (and performance or knowledge evidence, if set up as competencies), every assessment task across the top, and where each is assessed. It's built from the competencies linked in each activity's settings, and, with Question competencies, from each quiz question (shown as Q3, Q7…), so nothing extra needs typing in.

- Each row shows the competency's **description** (its full wording), not its title, as long titles are often cut off with "…". If the description leaves out the item's number, it's added from the title; with no description, the title is shown. Units keep their title. Evidence summaries, evidence packs and blank assessor guides do the same; review notes and one-line lists still use titles. So put the full wording in the description when you build a framework.
- A sub-point doesn't repeat its parent's wording where the parent is shown too. If a parent's description lists exactly its sub-points, the list becomes "(see sub-points)".
- ✓ means linked directly; *via unit* means the activity is linked to the whole unit or a level above, not to that row.
- Criteria no task assesses are highlighted and counted as **gaps**; a unit or element counts as assessed when anything under it is.
- Each task's tool version heads its column, and an **Assessment tasks** table lists each task's type, version, instructions for the assessor and assessment conditions (from Assessment tool details).
- Download as a landscape PDF, or as CSV, Excel and other formats.

Tip: make each assessment task its own activity. Moodle links competencies to a whole activity, so an assignment with Part A and Part B can't show which part covers which criterion.

## Credit transfer

For units a learner already holds from another RTO or an earlier enrolment, recognised without assessment. On **Sign off units**, staff who can sign off any learner (and rate competencies) open **Credit transfer**: choose the learner and units, who issued them, the date achieved, how it was verified (USI transcript, statement of attainment sighted, or other) and a note.

Each unit is rated Competent in the course with those details as the rating's note, shows a *Credit transfer* badge with the details on the evidence summary and in packs, and is reported as credit transfer in Unit results for SMS (AVETMISS 60; VET Information Standard: Concluded, Credit transfer applied, assessment type Not applicable), in the status change log and in SMS reconciliation. Removing a record leaves the rating in place (it is then reported as Competency achieved); rate the unit again to change it.

## SMS reconciliation

**Site administration → Reports → SMS reconciliation** (capability *Compare Moodle's unit results with the student management system*, managers by default) checks that the SMS and Moodle agree, before an auditor finds out they don't.

It works with any SMS that can export a custom report as CSV. The page has the same guidance under *How to get the file from your SMS*, and a template file.

**Set up once in your SMS.** Create a custom report (its report builder, query tool or export) on unit or subject enrolments, one row per learner per unit, with four columns headed exactly:

| Heading | What goes in it |
|---|---|
| `Learner ID` | The SMS's ID for the learner (client identifier or student number). Moodle must hold the same value in the field you match on (ID number by default, or username, email or a custom profile field). |
| `Unit code` | The unit's national code, the same as the competency's ID number in Moodle. |
| `Outcome` | The outcome code, in the same scheme as Moodle's reporting standard (*Unit results for SMS* settings): AVETMISS outcome identifiers, VET Information Standard status reasons, or your own codes. Blank or 70 for units still in progress. |
| `Date` | Optional: the outcome or activity end date. |

Filter it to the qualification, intake or period you're checking, keep units still in progress in it, export as CSV (comma or tab separated) with the heading row, and save it to rerun.

**Before the first run,** check that learner IDs and unit codes match between Moodle and the SMS, and that Moodle's reporting standard matches the codes your SMS exports. If the SMS exports its own codes or words (for example C and NYC), choose *Own codes* and enter them. If the SMS can't rename columns, type its headings under *Columns in the file*; common headings (Client Identifier, Student ID, Subject Identifier, Outcome Identifier - National and so on) are found automatically.

**Each time:** run the report, upload it, choose the Moodle courses to compare with (a category and its subcategories, or all) and the learner field, and **Compare**. "20 - Competency achieved" counts as 20, and case and spaces in IDs and unit codes don't matter. Fix each difference in Moodle or the SMS and run it again until only matches remain.

Each learner and unit gets a status, most serious first:

| Status | Meaning |
|---|---|
| In the SMS without a Moodle rating | A final result in the SMS with no rating in Moodle behind it. Find the evidence or correct the SMS. |
| Different result | Both have a result and they differ. |
| Not yet in the SMS | Rated in Moodle, but missing or still in progress in the SMS file (for learners the file covers). |
| Learner not in Moodle / Unit not in Moodle | The ID or unit code isn't in Moodle (fine for units delivered outside Moodle). |
| Matches | Same result, or in progress in both. |

Names link to the learner's evidence summary for the unit. Download every line (CSV, Excel and other formats) during the same session. The uploaded file isn't kept: each run is logged with who ran it, when, the file's name and SHA-256 checksum, and the totals, as a record that reconciliation is done.

## Course archives

*Site administration → Reports → Course archives* (capability *report/evidencereporter:archives*, managers by default)
keeps every learner's evidence packs for a course at site level, so they survive the course being deleted.

- **Made** automatically a set number of days after a course ends, or with *Archive now*. Both run in the background, one
  learner at a time.
- **Status:** *Being made* (with how many learners so far), *Complete*, or *Incomplete* when some learners' evidence
  couldn't be included; the archive's page says who and why. If the task is interrupted, the next try carries on where it
  stopped. Unfinished archives are tried again each night, up to 5 times, or with *Try again*.
- **Downloading:** one learner's file downloads straight away. *Prepare download* makes the whole archive in the
  background, split into parts no bigger than the setting (2 GB by default), and emails you when it's ready. Parts are
  deleted after 7 days; the archive stays. The server needs free temporary space for about one part, plus room in Moodle's
  file storage for the parts until they're deleted.
- **Deleting a course** with results and no complete archive emails the compliance managers.

## Export register

**Site administration → Reports → Export register** (capability *See the export register*, managers by default) records every evidence pack, bulk download and sample download as it's made: when, who, the type, the learner (or how many learners), what it covered, the redaction and feedback choices, the file name and size, and the **SHA-256 checksum of the ZIP**, plus the checksum of the manifest inside it.

- **Sent to:** record who each file was sent to and why (for example, *ASQA audit, January 2027*).
- **Check a file:** upload a ZIP to see whether it is exactly a file exported from here. A match shows when it was exported, by whom and who it was sent to; any change to the file, however small, means no match. The uploaded file isn't kept.
- Filter by type and date, and download the register (CSV, Excel and other formats).

Entries are never deleted automatically. When a learner's data is deleted (privacy), their entries stay but are anonymised, and their name leaves the file name.

## Change history

Auditors ask: *was anything changed after the fact?* **Change history** (beside each assessment in the evidence summary's *Assessment attempts*, for staff who can see all grades in the course) answers that for one learner and one assessment:

- **Grade and feedback changes**, oldest first, from the gradebook's own grade history: when, who, what changed (grade, feedback, overridden in the gradebook, locked, hidden), the grade before and after, and the feedback before and after.
- **Competency evidence log** for the units and criteria the assessment assesses: every rating, override and piece of evidence. Moodle adds to this log and never edits it.
- **Changes after sign-off** are flagged: anything changed after the unit was first rated is highlighted, with a count at the top, so you can check each one has a reason on record.

The same document goes in every evidence pack, in each assessment's folder (setting *Change history in packs*, on by default), with redaction applied. When the pack leaves out feedback, so does its change history.

**Keep grade history.** Moodle deletes grade history older than *Grade history lifetime* (*Site administration → Grades → General settings*). Set it to **Never delete history**; the change history warns when it isn't. Changes made directly in the database, outside Moodle, are not recorded anywhere Moodle can show.

## Settings

*Site administration → Plugins → Reports → Evidence Reporter*

| Setting | What it does |
|---|---|
| **Terminology profile** | The words documents, pages and emails use. *Australian VET* (the default), *Higher education* (Student, Unit of study, Learning outcome, Marker, Moderation, Achieved), *UK apprenticeships* (Apprentice, KSB, Apprenticeship standard, Met), *South African occupational* (Outcome, Qualification, Portfolio of evidence) or *Generic*. To change one word, use Moodle's language customisation on the `term_` strings (higher education wording: the strings ending in `_highered`). |
| **Similarity checks** | Shows the result from your similarity plugin (Turnitin, Ouriginal, Copyleaks or any plugin using Moodle's plagiarism API) beside assignment evidence, as the same badge and link the plugin shows in the assignment. Staff who can grade the activity see it; learners don't. Choose summary and report only (default), also in evidence packs (as text), or off. The full similarity report stays in the similarity tool. |
| **Gradebook adjustments** | When an assessment sits in its own gradebook category with penalty items (late, academic misconduct), documents show the category total as the final result, each penalty with its feedback, the calculation, and any hand override. Choose full detail, "Adjusted" only, or off. Penalties whose names contain academic integrity words (misconduct, plagiarism…) are flagged so reviewers check the evidence is still valid. |
| **Profile per framework** | For dual-sector providers (e.g. VET and degrees): give a framework its own profile. Only frameworks with their own profile are listed; add one with **Add a framework** (or set it back to the site profile to remove it). The rest use the site profile. Documents use the profile of the frameworks they cover; a learning plan mixing frameworks with different profiles uses the site profile. |
| **Branding per profile** | An organisation name and sign-off statement for each profile, e.g. "Example TAFE" for VET and "Example University" for higher education. |
| **Organisation name, logo, header and footer text** | Shown at the top and end of the summary, every PDF and the README. The name defaults to the site name. |
| **Evidence pack file name** | A pattern using `{document}`, `{learner}`, `{covering}`, `{date}` and `{orgname}`. `{learner}` is required, so bulk downloads never collide. |
| **Date format** and **Time format** | How Evidence Reporter shows dates and times everywhere: as the site's language (the default), DD/MM/YYYY, MM/DD/YYYY, YYYY-MM-DD, 27 November 2026, 27 Nov 2026 or November 27, 2026; and the language's clock, 24-hour or 12-hour. File names always use year-month-day. |
| **Required tool details** | The assessment tool details that must be filled in before marking (see *Before marking*). Version, review date and reviewer by default. |
| **Fewest responses shown** | In the Assessment feedback report, results from fewer responses are hidden to keep answers confidential. Default 5. |
| **Hold grades until RA and LLN are recorded** | For assessments that count toward the final grade: keep grades and feedback hidden until RA and LLN are recorded for every learner (see *RA and LLN before release*). On by default. |
| **Release held grades group by group** | In activities with separate groups, release each group's grades once everyone in that group is recorded, without waiting for the other groups. On by default. |
| **Attempts allowed** | For databases, forums, workshops and checklists, which have no attempt limit of their own: the number shown on the marking page ("Attempt 2 of 3") and when **No attempts left** appears. Default 3; 0 for no limit. |
| **Summary sections** | Show or hide the evidence detail, the assessment attempts and the sign-off block. |
| **Change history in packs** | Add each assessment's change history to evidence packs. On by default. |
| **Sign-off heading and statement** | Your own heading (e.g. "Assessor declaration") and a declaration printed above the signature lines. |

The page also lists the evidence sources found on the site.

## Assessor credentials

Auditors check that every judgement was made by someone with the right credentials. Evidence Reporter can show each
assessor's credentials beside their name, on the evidence summary, in evidence packs and in custom reports (column
*Assessor credentials*).

1. Create custom user profile fields for the credentials (*Site administration → Users → User profile fields*), for
   example in a category called *Assessor credentials*:

   | Short name | Type | Holds |
   |---|---|---|
   | `cred_tae` | Drop-down menu | Training and assessment credential |
   | `cred_vocational` | Text area | Units or qualifications they hold vocational competency in |
   | `cred_currency_date` | Date/Time | When industry currency was last reviewed |
   | `cred_currency_due` | Date/Time | When it's next due for review |
   | `cred_validator` | Checkbox | Approved to validate assessment |

   Set **Locked** so staff can't change their own, and choose who may see them (**Visible to everyone** lets
   learners see their assessor's credentials; with **Not visible** only people who can see hidden profile details,
   such as managers, see them).
2. Keep the full record in your student management system and copy the current values in with *Upload users*
   (columns `profile_field_cred_tae`, `profile_field_cred_currency_due` and so on).
3. In the Evidence Reporter settings, under *Assessor credentials*, choose the **Credential fields** to show and the
   **Currency review due** date field.

Evidence recorded after the assessor's currency review date is flagged *Currency review overdue on this date*;
assessors with no date are flagged *No currency review date recorded*. Profile fields hold only current values, so
renewing an assessor's currency moves their date forward and clears earlier flags: the student management system
remains the record of what was held when. Credentials still show when staff names are redacted.

## Evidence sources

An evidence source is what Evidence Reporter knows about one activity type: where the learner's work is, what counts as feedback, and what goes in the evidence pack. Built in: **Assignment**, **Quiz**, **Database**, **Forum** (grades, posts and replies), **H5P** (attempts, scores, results by question), **SCORM** (attempts, status and score per SCO), **Workshop** (submission, reviews received with peers anonymised, grade for assessing), **Attendance** (sessions, status and remarks; when installed) and **Checklist** (when installed). Other activities still appear, linked to the activity page with their gradebook feedback.

Other plugins can add a source for their own activity type, or replace a built-in one, with the `\report_evidencereporter\hook\collect_sources` hook. Extend `\report_evidencereporter\local\source\base` and override what applies: `get_url()`, `get_row_fields_sql()`, `has_own_feedback()` and `get_feedback_html()`, `shows_current_state()`, `can_view_unreleased()` and `add_records_to_pack()`. The pack's building blocks (`learner_rows()`, `table_row()`, `html_to_pdf()`, `add_content()`, `add_file()`) are public for this. In your plugin's `db/hooks.php`:

```php
$callbacks = [[
    'hook' => \report_evidencereporter\hook\collect_sources::class,
    'callback' => [\mod_example\local\evidence_source::class, 'register'],
]];
```

`tests/fixtures/test_source.php` is a complete small example.

## Checklist activities

If the [Checklist](https://moodle.org/plugins/mod_checklist) activity is installed and a checklist is linked to a competency:

- **View evidence** opens the learner's checklist report, with their marks and comments on one page.
- **Feedback** lists every item with its mark and the comments on it, with who wrote them. Teacher-marked checklists show the assessor's Yes or No; learner-marked ones show which items the learner ticked.
- The **evidence pack** includes a Checklist record PDF per checklist.

Checklists record competency evidence when they're completed, so set the checklist's activity completion (for example, a required percentage of items) to match what counts as competent.

### Compliance dashboard

**Site administration > Reports > Compliance dashboard** (for compliance managers: the validate capability) shows a qualification at a glance. Choose its course category and each unit gets a red, amber or green light, with the reason: tools without a current pre-use review, mapping gaps, validation overdue or never done, assessors without current credentials, and open or overdue improvement actions. Open a unit to see everything about it and **download its audit pack** (one ZIP with an index), or make its learners' evidence packs in the background. Find a learner to see every unit they're doing, with their summary and evidence pack.

### Observing learners

For teacher-marked checklists, **Observe learners** (in the checklist's More menu, on the marking page, or from the Marking nudge block) marks learners by tapping, without changing the Checklist plugin:

- **Observe a group:** choose the group, date, setting and observer. Learners run down the side and items across the top. Tap a cell to cycle not marked, Yes, No; tap an item for everyone present; tap a learner's name for all their items. Tick **Absent** for anyone who isn't there.
- **Layouts for a group:** Learners down the side, Items down the side, or One item at a time (every learner under one item, with big buttons: made for phones, which open in it until you choose). Each user's choice is remembered.
- **Observe one learner:** big Yes and No buttons, a comment on each item, and **Overall comments**.
- Every tap is saved straight away. The checklist's own marks, comments, grade and completion are kept up to date, and an item stays Yes once it's been seen on any occasion.
- **Finish** the session with the assessor's declaration. Each session is a dated occasion that appears in the learner's feedback, the evidence pack and the summary.
- **In the Moodle app:** an **Observe learners** tab in the course (for those who can observe there) lists each checklist with its progress and sessions in progress, starts a session for a group or one learner, and marks one item at a time or one learner at a time, with comments, overall comments, Absent and Finish. Turn on mobile web services first (Site administration > Mobile app > Mobile settings). It uses the web services `report_evidencereporter_observe_start` and `report_evidencereporter_observe_update`, which are in the Moodle app's service.

## Quiz questions as supporting evidence

With a plugin that maps questions to competencies installed, questions mapped in the question bank appear as supporting evidence. Evidence Reporter reads either of these, or both together:

- **Question competencies** (`qbank_competencies`), the companion plugin (Moodle 5.0+). Mappings cover every version of a question and go with course backups.
- **Question Bank Competency Mapping** (`qbank_comp_ext`), a free plugin on the Moodle Marketplace (Moodle 4.5+). It maps each version of a question separately; Evidence Reporter treats a question as mapped if any of its versions is.

The printable summary then shows, under each competency, a **Supporting evidence: quiz questions** table:

- One block per quiz attempt with the **quiz result** (*Satisfactory* or *Not satisfactory*, from the quiz's grade to pass) and grade.
- Each mapped question in that attempt with its number, mark and result (*Passed*, *Not passed*, *Awaiting marking*), and links to **View answer** (that question in the learner's attempt) and, for markers, **Comment or override mark**.
- Flags where things disagree: a question **passed in a quiz that wasn't satisfactory**, a question **not passed in a satisfactory quiz**, and a quiz that **isn't linked to the competency** in its own settings.

Question results are supporting evidence only. They never rate a competency or count as evidence on their own. The same access and release rules apply as for attempts: marks and results stay hidden until the quiz would show them. Questions drawn at random are included for the learners who got them. A question counts as passed with full marks, or with the share of its marks set in Question competencies' settings when that plugin is installed. The section follows the **Assessment attempts** summary setting, and the evidence pack's summary PDF includes it.

## Notifications

Evidence Reporter emails people when it's their turn, and when an assessment tool changes after its pre-use review. Each comes through Moodle's messaging, so it arrives by email and in the notification bell; people can change that in their notification preferences.

**Straight away**
- **Pre-use review asked for**: tick "This tool is ready: ask for its pre-use review" in Assessment tool details and save. Everyone who keeps the validation log is told.
- **Pre-use review finalised**: whoever asked, and the course's editing teachers, are told it's approved, or which checks weren't met.
- **Ready to finalise**: when every validator has declared their independence and confirmed, whoever is recording the validation is told.
- **Action for you**: when someone is given an action (a finalised validation or pre-use review, or the improvement register).
- **Changed after its pre-use review**: the tool's instructions, grade settings, grading method, rubric or marking guide, or linked competencies changed with the same version. The compliance managers, the reviewers and the course's editing teachers are told once per change, with who last saved the rubric or guide. The tool's status shows "changed since" until it has a new version and review. An assessment added to a running course with no pre-use review is reported the same way.

**In a daily summary** (one email per person, only when something's waiting)
- Assessors: submissions waiting past the amber and red marking thresholds; units ready to sign off.
- Whoever reconciles with the SMS: unit results recorded since the last summary.
- Compliance managers: tools without a current pre-use review in courses starting within 30 days or running; units whose validation is overdue or due soon.
- Anyone with an action: actions due within a week, or overdue.

Each line is sent once; anything still overdue comes back once a week. The summary task runs at 6:23 each morning (change it in Scheduled tasks); the change watch runs every 30 minutes.

## Competency rules

Moodle sets every competency added to a course, and every activity linked to a competency, to **Attach evidence**: when the learner completes the course or activity, a "course completed" or "activity completed" note is added to their evidence for each one. With the assessor making every judgement, those notes are clutter.

- **Competency rules** (course menu, or a category's menu for all its courses and subcategories) shows how many links have each rule and sets them all to **Do nothing**, with activity links as an option (off by default: an activity's Attach evidence records that the learner completed it). Send for review and Complete competency are changed too. Needs `moodle/competency:coursecompetencyconfigure`.
- **New competency rules** (Evidence Reporter settings; default course competencies only, or course competencies and activity links): new links are set to Do nothing within about 5 minutes. A link someone changes on purpose afterwards is left alone, and so are links made before the setting was turned on.
- Sign off units already adds a missing unit to the course with Do nothing.

## Adding to a competency framework

Moodle's **Import competency framework** always makes a new framework. Once a framework is linked to courses, activities and learning plan templates, it can't simply be replaced, so a new elective or a training package update has to be added to the framework in use. **Site administration > Competencies > Add to a competency framework** does this: choose the framework, upload a CSV in the Import competency framework format (the same file you'd import, or one exported from Moodle), and preview what would change before anything is saved.

- Competencies are matched by **ID number**. Ones already in the framework are left exactly as they are: never renamed, moved or deleted. The preview lists any whose name or parent differs in the file.
- New competencies go under their parent, which can already be in the framework or be added from the same file. They're added at the end of their parent's list.
- Rows that can't be added (no ID number, a parent that isn't anywhere, a duplicate ID number) are listed and skipped. A file whose framework row names a different framework is refused.
- Rules, scales and cross-references in the file aren't imported.

Needs `moodle/competency:competencymanage` on the framework.

## Assessor guides (blank assessment tools)

Every activity Evidence Reporter reads evidence from (assignments, quizzes, forums, checklists, workshops, databases, H5P, SCORM and attendance) gets a **blank assessor guide**: the assessment tool as an assessor uses it, with no learner in it. Use it for review before use, validation and audits. Download it from **Assessment tool details → Download the assessor guide (PDF)** in the activity's settings, from the activity's More menu, or at `/report/evidencereporter/assessorguide.php?cmid=…`. Teachers, editing teachers and managers can download it (capability `report/evidencereporter:assessorguide`).

For a quiz, the PDF contains:

- **Tool details**: course, activity, tool version, review date and reviewer.
- **Units** covered: the top-level competencies of everything the quiz and its questions are linked to.
- Blank **learner and assessment details** (name, ID, assessor, dates, location).
- **Instructions and conditions**: assessor instructions, the quiz description, conditions, resources allowed, time limit, attempts, open and close dates, grade to pass.
- **Reasonable adjustment** guidance, with space to record adjustments made.
- **Every question** in order, each with its **model answer**, any marking notes (the question's general feedback), Satisfactory / Not satisfactory boxes, a specific feedback box, and the competencies it's mapped to in small print (with either mapping plugin installed). Model answers come from the question's right answer; essays use **Information for graders**. Random questions list every question in the pool.
- A **mapping matrix**: each competency, the questions mapped to it, and whether the quiz is linked to it.
- An **outcome summary** with a row per allowed attempt (up to three), general feedback, the task outcome and assessor and learner sign-off.
- **Review notes**: what the tool is missing (no model answer, no version or review date, no pass mark, random questions, questions mapped to competencies the quiz isn't linked to).

Images in questions are shown as a note to see the question in Moodle.

For any other activity, the PDF has the same tool details, units, learner details, reasonable adjustment and sign-off sections, and:

- **Instructions and conditions** with the activity's own settings: its description, submission types (assignments), dates (due, cut-off, open and close), attempts allowed (assignments) and the grade to pass, or the scale and the first satisfactory value.
- How it's judged, depending on how it's marked:
  - **PC matrix** (assignments with PC matrix feedback on): each linked criterion with Met / Not yet boxes and room for the evidence and comment. This replaces the criteria table.
  - **Rubric**: every criterion with its levels and scores to tick, and room for a remark. **Marking guide**: each criterion with its notes for markers, the maximum score and room for the score and remark (assignments and whole-forum grading).
  - **Checklist items** with Satisfactory / Not satisfactory boxes; headings stay as headings and optional items are marked.
  - The workshop's **assessment form**: each aspect with its maximum score, the error statements, or the rubric levels.
  - **Criteria assessed**: every competency the activity is linked to, with Satisfactory / Not satisfactory boxes and a comment column.
- **Evidence collected**: room to note what was submitted or observed.
- **Review notes**: also flags an activity with no grade, a PC matrix with no linked competencies and a checklist with no items.

### Assessment tool details

Activities Evidence Reporter reads get an **Assessment tool details** section in their settings: tool version, reviewed before use on, reviewed by, assessment conditions, resources allowed, instructions for the assessor and reasonable adjustment guidance. Moodle doesn't hold these anywhere else. They're removed when the activity is deleted. They aren't copied by backup and restore or course copy yet.

### In evidence packs

With **Include blank assessor guides in evidence packs** on (the default), each activity's folder in the pack gets its blank guide: the tool the learner was assessed with.

## Marking page

A bookmarkable page for assessors: what needs marking, what's missing feedback and which reasonable adjustments need
confirming, per learner and assessment. Open it from the course's **Reports > Marking**, or go to
`/report/evidencereporter/marking.php` for **All my courses** (one line per course you mark in).

- **Pick the unit** (or all units the course delivers): its assessments are the columns, learners the rows. Assessors
  don't need to know the mapping: an assessment belongs to a unit when it's linked to anything in it.
- **Each cell** shows the status and links to where you mark it (the assignment grader, the quiz's manual grading, or
  the gradebook): Not submitted, In progress, To mark (with days waiting), Feedback needed (Not satisfactory with no
  feedback, flagged), Not satisfactory: awaiting resubmission, Marked, not released (marking workflow), Satisfactory,
  with the grade and attempt (e.g. "Attempt 1 of 3"). Satisfactory and Not satisfactory follow the grade item's grade to
  pass.
- **Colours:** blue waiting to be marked; amber after 7 days, red after 14 (site settings *Amber after* and *Red after*).
  Rows with the most urgent marking come first.
- **Reasonable adjustments:** each cell shows "RA: none needed" or how many are recorded, and any Moodle overrides or extensions
  still to confirm, linking to the assessment's Reasonable adjustments page (where the activity records them).
- **Sign-off:** a unit is **Ready to sign off** when all its assessments are Satisfactory and the unit isn't rated in the
  course yet; it links to the learner's rating page. Each row also links to the learner's evidence summary.
- **RA and LLN:** under each assessment heading, how many learners still need RA and LLN recorded, and **Grades held**
  while its grades are held. A unit isn't **Ready to sign off** until RA and LLN are recorded for its assessments; until
  then it shows *Ready once RA/LLN recorded*. The **RA/LLN** column opens the learner's own RA and LLN page (every
  assessment in the course).
- **Learning plan:** links to the learner's learning plans that cover the course's units (or the unit picked).
- **Who:** `report/evidencereporter:marking` (teachers and managers by default), limited to their groups when the course
  uses separate groups.

## Signing off units

Moodle rates a unit for a learner one at a time in the Competency breakdown report, which lists every element and
criterion as well. **Sign off units** (in the course navigation, and linked from *Ready to sign off* on the Marking
page) shows just the course's units for each learner, group by group:

- **Ready**: every assessment for the unit is satisfactory and RA and LLN are recorded. Tick it.
- **Waiting on n assessment(s)** or **RA/LLN to record**: not ready yet.
- **Competent** / **Not yet competent**: already rated; opens the rating.
- **RPL granted**: rated Competent through RPL in an RPL course (one with an RPL evidence assignment, or matching the
  SMS RPL course pattern). Nothing to do here; it links to the RPL rating and isn't counted as waiting or ready. The
  RPL decision itself is signed off in the RPL course, where this page works the same way.

Tick units (or use **Sign off all ready**), add a note if you like, review the list, and confirm. Each is rated
Competent with Moodle's own rating, the same as the Rate button, so the evidence trail, learning plans, the status
change log and SMS reports all follow. Each one is checked again on confirming, so nothing already rated is changed.

Not yet competent is never done in bulk: use **Rate** in the cell to open Moodle's rating window for that learner and
unit. Users need *moodle/competency:competencygrade* and the marking capability. Only ready units can be ticked,
unless the user has *report/evidencereporter:signoffany* (managers by default).

The unit itself must be a course competency (rule *Do nothing*, not linked to activities) to be rated in the course.
If only its criteria are in the course, the page lists the unit and, for users who manage course competencies, offers
**Add these units to the course**.

## Reasonable adjustments

Record each reasonable adjustment made for a learner in an assessment: what was adjusted (extra time, a reader, a scribe,
spoken responses, an alternative format and so on), the details, the reason and who approved it.

- **Which courses:** *Record reasonable adjustments for* picks the terminology profiles that use them (Australian VET
  and UK apprenticeships by default). An activity follows the profile of the frameworks it's linked to, so a higher
  education course shows nothing about adjustments. Untick every profile to turn the feature off.

- **Where:** RA is recorded with LLN on each activity's **More > RA and LLN** page (see *RA and LLN before release*).
  For an adjustment that needs its reason and approver on record, **Detailed reasonable adjustments** at the foot of
  that page (or **Record an adjustment for** on a learner's evidence summary) records one; it then counts as RA: Yes on
  the RA and LLN page, shown there and not asked for again.
- **Moodle's own:** quiz user overrides, assignment user overrides and assignment extensions are shown as a hint under
  the learner's RA details until RA is answered, and can be confirmed with a reason and approver on the detailed page.
- **Where they appear, per assessment:** the evidence summary and the evidence pack's summary PDF list every assessment
  linked to the learner's competencies, with its adjustments, "No adjustment needed" (with who recorded it and when) or
  "Not recorded"; each competency's evidence ends with a "Reasonable adjustment" line for its assessments; validation
  sample registers have a column (the learner's adjustments in that course and unit, "No adjustment needed" or "Not
  recorded").
- **Who sees them:** staff with `report/evidencereporter:viewadjustments` (teachers and managers by default) see
  adjustments and reasons; `report/evidencereporter:manageadjustments` records them. Learners see their own unless
  *Learners see their own adjustments* is off.
- **Reasons in downloads:** evidence packs, bulk downloads and sample downloads show each adjustment and that a reason
  was recorded, but leave the reason out, unless *Include reasons in downloads* is on. Reasons may touch on disability
  or health.
- Changes are logged (events), the privacy provider exports and deletes them, and they're deleted with their activity.

## RA and LLN before release

For every learner in an assessment, the assessor records whether a **reasonable adjustment (RA)** was made and whether
the learner had **language, literacy and numeracy (LLN)** needs or support, with details for each "yes". Assessments
that count toward the final grade aren't released until every learner is recorded, or, with separate groups, until
everyone in the learner's group is.

- **Where:** each activity's **More > RA and LLN** page, or the *RA/LLN* link under each assessment on the marking page
  (which shows how many learners are still to record, and a **Grades held** badge). The page starts with a short
  explainer of both terms and what to do, and says plainly that grades are held until it's done.
- **How:** for each learner, tick **Yes** or **No** for RA and for LLN; **Yes** opens a details box to describe what was
  done. Nothing is ticked to begin with, and only what you tick is saved: a learner you haven't checked stays *Not
  recorded* (or *Partly recorded* with one of the two answered), so correcting one learner never records the others.
  The tick box in each Yes or No column heading ticks or unticks that whole column, for when everyone's the same. A
  learner with a detailed adjustment on the Reasonable adjustments page has it ready in the RA details box, should RA be
  Yes.
- **What's held:** grade items that count toward the course total. Items with no grade, a weight of 0 (Natural or
  Weighted mean), or in a category that itself doesn't count, aren't held. Held means hidden in the gradebook, which
  also hides assignment feedback. Until every learner is recorded, the whole grade item is hidden; then the hidden
  setting it had is put back. If a teacher shows a held item, it's hidden again and shown once the hold lifts. A learner
  who joins after that has only their own grade held, so other learners' released grades stay visible.
  An assessment built before anyone is enrolled is held when learners join.
- **Group by group:** in activities with **separate groups**, each group is released once everyone in it is recorded, so
  one assessor doesn't wait for another. A learner in several groups waits for all of them, and learners in no group are
  released together. Only participation groups in the activity's grouping count. Someone who joins a released group has
  only their own grade held. The RA and LLN page and the **Grades held** badge show what applies to the learners you're
  looking at. Without separate groups, or with **Release held grades group by group** off, everyone waits for everyone.
- **Attempts share records:** activities in one gradebook category (no subcategories, two or more activities) that
  takes the **Highest grade**, or whose activities are all linked to the same competencies, are treated as attempts of
  one assessment. A learner recorded in one is recorded in all, so a resubmission isn't held and nothing is entered
  twice. The later attempt's page shows "Carried over from …"; a record is kept for it only if its answers differ.
- **Already graded:** assessments with grades when holds begin (on upgrade, or when the setting is turned on) aren't
  held as a whole, so grades learners can see stay visible. Learners without a grade in them are still held one by
  one.
- **Defaults for a course or category:** *RA and LLN defaults* (in the course's reports, the category's menu, and a
  link at the foot of each RA and LLN page) sets RA and LLN once, for everyone or for individual learners, with what
  it's based on (for example the enrolment interview or pre-training review). A default answers RA and LLN in every
  assessment below until the assessor records something different for an item, so learners covered by it are recorded
  and their grades aren't held. Which applies, for RA and LLN separately: the learner's own default (course, then each
  category up to the top), then the default for everyone (course, then each category); a detailed adjustment still
  beats a default "No adjustment needed". The RA and LLN page shows where each default came from ("LLN from Course
  default for everyone, set … by …: Pre-training review"), ticked in place; the assessor changes it only if that
  assessment was different (saving the page with it unchanged doesn't make it the assessor's answer). When the learner
  is graded, the answers from a default are written to their record there, with where they came from, so later
  changes to the default don't alter what applied when the work was judged. Learners' defaults can be imported from a
  CSV file (columns username, ra, radetails, lln, llndetails, basis; an email or idnumber column can stand in for username); a
  template with those headings and one example row (to delete before importing) can be downloaded from the page. Needs
  *report/evidencereporter:managedefaults* (editing teachers in their courses, managers). A course's default for
  everyone is backed up with the course; learners' defaults aren't.
- **One learner at a time:** the marking page's **RA/LLN** column opens a learner's own RA and LLN page: every
  assessment in the course in one table, with the same tick boxes, tick-all boxes and details, and a *Grades held*
  badge on the assessments whose grades are waiting.
- **Nudges:** the marking page counts *RA/LLN to record* (per course, on *All my courses* or one category's courses, and
  on the Marking nudge block on the Dashboard, a course page or a category page), shows how many learners are left under
  each assessment, and only offers **Ready to sign off** once RA and LLN are recorded (*Ready once RA/LLN recorded*
  until then, linking to the learner's page). On the evidence summary and evidence pack, staff see an alert listing the
  assessments still to record, and each competency is flagged **RA/LLN not recorded**, rolled up from criteria to their
  units and qualification. The flag becomes **Evidence complete, RA/LLN missing** when the competency is rated
  proficient or everything under it has evidence. Learners don't see these flags on their own summary or pack.
- **When:** each record keeps the date and time it was saved and who saved it, shown on the RA and LLN pages and in the
  LLN table of the summary and evidence pack ("Recorded 27/11/2026, 14:05 by …").
- **Where it shows:** the evidence summary and evidence pack list LLN by assessment ("No LLN support needed", the
  details, or "Not recorded") beside reasonable adjustments, with who recorded it and when, and each competency's
  evidence ends with an LLN line; a recorded RA appears as "Adjustment made" when there's no detailed adjustment.
  Validation sample registers have an LLN column. The "none" wording for RA and LLN can be changed under Reasonable
  adjustments in the settings, e.g. "Discussed with learner: no adjustment needed" if that is your process.
- **Setting:** *Hold grades until RA and LLN are recorded* (on by default) applies to frameworks that record reasonable
  adjustments (*Record reasonable adjustments for*). Holds are re-checked when learners or grade items change, and
  hourly (*Check release holds for RA and LLN*).
- **Limits:** quizzes show their own marks by their review options, which the hold doesn't change (the gradebook grade
  is held). If a teacher shows a held item and then hides it again before the hold lifts, it's shown when the hold
  lifts.
- Who sees and records them, logging and privacy work as for reasonable adjustments.

## Before marking

The order assessors work in: the assessment tool's details are filled in, the learner's RA and LLN are recorded, then
the work is marked.

- **Check before marking** (on the marking page, each marker's own choice): when something's still to do for a learner,
  their cell opens a short checklist instead of the grader. 1. **Assessment tool details**: done, or which required
  details are missing, with **Fill in the tool details** for those who can edit the activity, or **Let the editing
  teachers know** for those who can't (a Moodle message to everyone who can edit the activity; the checklist then shows
  who told them and when). 2. **Reasonable adjustment and LLN** for this learner, with the same Yes and No tick boxes.
  3. **Start marking** opens the grader. Marking is never blocked: **Mark anyway** works too, and is noted in the log
  (*Marking started before checks*). When everything's done, the cell goes straight to the grader.
- **Warnings where marking happens:** the activities' own marking pages (assignment submissions and grader, quiz
  results, database entries, workshop, checklist report, forum) tell markers what's missing, with the same links.
- **Required tool details** (setting): which assessment tool details must be filled in. By default the tool version,
  the review date and who reviewed it. Example text doesn't count. The marking page shows **Tool details missing**
  under an assessment until they're done.
- **Groups:** assessors only see, and record RA and LLN for, learners in their groups when the course or activity uses
  separate groups.

## Learner feedback on assessments

Learners give feedback on each assessment with Moodle's own Feedback activity: one survey after each assessment, set
to anonymous. Evidence Reporter collates it.

- **Which assessment a survey is about:** read from the survey's *Restrict access* (available once a particular
  assessment is complete, or has a grade), or chosen under **Feedback on an assessment > Feedback on** in the
  survey's settings.
- **On the learner's record** (summary and evidence pack): only "Feedback was offered after 3 of 4 assessments".
  Never whether they answered, or what. A survey counts as offered once it's open to the learner (or they've
  answered it).
- **Assessment feedback report** (course *Reports*, and each course category's menu; for editing teachers and
  managers): response rates per survey, then each question's results, with the same question combined across
  surveys (rating averages and the spread of answers, and written comments in no particular order), for the whole
  course or one unit, or a whole category. No names. Results from fewer responses than **Fewest responses shown**
  (default 5) are hidden so answers can't be traced in small groups. Download as CSV for the continuous-improvement
  file.
- Feedback is voluntary: offer it after every assessment and prompt for it, but don't make it a condition of
  anything a learner is owed. Resetting a course deletes its Feedback responses, so roll courses over by backup and
  restore instead (see *Rolling courses over*), or download the report first.

## Rolling courses over

Back up the course and restore it as a new course (for example into a new sub-category for the next intake), rather
than resetting it. Moodle brings the activities, competency links, Restrict access, gradebook and Feedback surveys;
Evidence Reporter brings each activity's assessment tool details and which assessment each survey asks about (pointed
at the restored copies). Learner records (RA and LLN, adjustments, attempt history, release holds) stay with the
original course as that intake's record, and the new intake's assessments are held until RA and LLN are recorded for
its learners. Duplicating an activity copies its tool details too.

## Learner identity and redaction

Every official document (the printable summary, each PDF in an evidence pack, the pack README and the bulk index) shows the learner's **name, username, ID number** (if set) and **learner reference**. The reference (e.g. `L-3F9A12C0`) is worked out from the learner's ID and the site, so it's the same on every document for that learner, but it doesn't say who they are.

To share evidence without identifying people, tick any of the **Redact** boxes on the summary page or the bulk download form:

| Option | What's removed |
|---|---|
| Learner name | The learner's name, from every document and file name, and from feedback, comments, notes, evidence descriptions, quiz responses, online text and prior learning details |
| Learner username | Username, ID number and email address, in the same places |
| Staff names | Assessors, markers, raters, comment authors and whoever generated the document |

On the summary page, changing a box reloads the page with the redaction applied, and **Download evidence pack** uses the same choices. Redaction happens on the server, so nothing redacted ever reaches the browser or the ZIP. With the name or username redacted, file names use the learner reference.

Not redacted: files that learners submitted or assessors uploaded (documents, annotated PDFs, prior learning attachments) are included as they are, apart from their file names. Check them before sharing. Each redacted document says what was redacted. Single name parts with no letters in them (for example a surname of "09") are only redacted as part of the full name, so dates and times stay readable.

## Assessment attempts

Moodle only logs competency evidence when an activity's completion first changes to complete. A failed attempt (where completion needs a pass) never becomes evidence, and a resubmission doesn't log anything new. Evidence Reporter reads every attempt from the activities themselves:

- **Assessment attempts** report source: one row per assessed assignment attempt and finished quiz attempt, failed ones included, for each competency linked to the activity. It shows the attempt number, dates, grade with Pass/Fail, marker, *that attempt's* feedback, release status and a link. For quizzes the feedback is a link to the attempt review with every question on one page: the learner's answers with all their feedback and any marker comments. Filter by *Outcome* (Pass / Fail / No grade to pass) or *Latest attempt only*.
- **Attempt history** column on the evidence report: the full attempt history of the row's activity in one cell.
- **Assessment attempts** table on the printable summary, under each competency.

Release rules carry over: assignment attempts follow marking workflow and gradebook hiding, and quiz marks and feedback follow the quiz's review options, so learners never see more than the activity itself would show them. Supported: assignments (each graded attempt, with files from every submission and feedback plugin, e.g. Poodll audio and video recordings and feedback; for add-ons that keep content outside Moodle, such as Cloud Poodll, the link or transcript the plugin shows), quizzes (each finished attempt) and databases (each **rated** entry, whatever the rating, with all the entry's comments, dated and named, as the feedback). Forums don't have attempts; instead, under each competency a forum is linked to, the summary lists the learner's **forum contributions**: the whole-forum grade first (with its rubric or marking guide), then the ratings result, then each post with what it replied to, its rating, attachments and similarity results (staff only). A reply to another learner shows only "another learner", the subject and a 30-word excerpt, so other learners' names and work stay out of the evidence; staff are named unless redacted. Ungraded submissions and unrated entries don't appear until they are graded or rated.

**Attempt history for databases, forums, workshops and checklists.** These activities have no attempts of their own: the learner edits the same entry, post or checklist, and the assessor re-marks it and edits their comments. So when an assessor marks one **Not satisfactory** (below the grade item's *Grade to pass*), Evidence Reporter keeps a snapshot: the result, the assessor, the date and the feedback (gradebook feedback, checklist comments, comments on database entries, and the assessor's replies to the learner's forum posts). The snapshot keeps gathering feedback until the learner does more work or is marked again, then it is closed, so later edits and overwritten comments don't change it. Re-marking before the learner does anything updates the same attempt. Satisfactory results aren't snapshotted; the live result is the latest attempt. Assessors mark as they always have. After upgrading, earlier Not satisfactory marking is filled in from the gradebook's history (feedback only; comments from back then can't be dated to an attempt). The trail shows on the summary, in the evidence pack and on the marking page ("Attempt 2 of 3", **No attempts left**); the number allowed is the **Attempts allowed** setting (default 3).

**Databases as assessments:** turn on *Ratings* in the database settings (for example, a *Not satisfactory, Satisfactory* scale with *Maximum rating*), set a *Grade to pass*, and use the completion condition *Receive a grade → Passing grade*. Assessors rate each entry and write their feedback as comments on it.

## Group assignments

When *Students submit in groups* is on, Moodle keeps the submitted work against the group. Evidence Reporter puts that work
in the pack of every learner in the group, and shows the group, its grouping and the other learners in it on the attempt
record and the evidence summary. Each learner keeps their own grade and feedback.

Moodle only knows who is in a group *now*. If a learner joined after the work was submitted, or has since changed groups so
their group's submission can't be found, the record says so and a person should check. Avoid changing groups once they've
submitted. Redacting names also redacts the other learners in the group, but not inside uploaded files.

Learners are still judged one by one. The pre-use review warns when nothing shows each learner's own contribution: fill in
*How each learner's contribution is judged* in the assessment tool details, or have another assessment for every unit the
group assignment covers that each learner does on their own.

## Multiple markers

Moodle 5.2 and later can have several markers for an assignment (marking workflow and marker allocation on, *Markers* 2 or
more). Evidence Reporter shows staff each marker's mark, its date, and how the final grade was worked out, on the evidence
summary and attempt record. The marking page shows how many markers are done, and work you've given your mark for stops
counting as waiting for you. Every marker counts as having assessed the learner, for appeals and validation. Moodle keeps
one feedback comment for the final grade, shared by the markers. Earlier versions of Moodle keep only the final grade and
who saved it.

## Printable evidence summary

Each learner has a **Competency evidence summary**, suitable for printing or saving as a PDF to hand to an auditor. Open it from:

- the **Print evidence summary** column in the report, or
- the learner's profile → *Reports* → *Competency evidence summary*.

### What it covers

Use **Covering** at the top of the page to choose:

| Option | Covers |
|---|---|
| **Active learning plans** (the default) | All the learner's active plans together, e.g. a core plan from a template plus an electives plan. Each plan gets its own heading. |
| **Learning plan: …** | One plan, active or completed |
| **Units with evidence** | Every unit the learner has evidence in, and everything beneath it, grouped by framework. The default for learners without a learning plan, so plans are optional: link competencies to activities in courses and the evidence shows up. Units not started (e.g. electives not taken) are left out. |
| **Unit: …** | One unit and everything beneath it. Handy for clustered delivery: when an auditor samples one unit, shared tasks show only against that unit. Units are those in the learner's plans, then the top level of each framework (or the children of a framework's only top-level competency, e.g. the qualification). |
| **Competency framework: …** | Every competency in the framework, including ones the learner isn't enrolled in |

**Course** (beside Covering, when the learner has evidence in more than one course) narrows the summary to one of
the learner's courses: the units that course covers (and those above them), only the evidence, attempts, records and
reasonable adjustments from it, and the ratings given in that course. Only courses with evidence for what's covered,
and that you may see, are listed. Printing and the evidence pack follow the same choice, and the course is named in
the learner details.

A plan covers each competency in it **and everything beneath it**. If a plan holds units, the summary also shows their elements, performance criteria and evidence items, which is usually where the evidence sits.

If the learner has no active plan, the default is their most recent plan. With no plans at all, it's the framework (or you choose, if there's more than one). Draft plans are left out until they're active.

For a **completed** plan, ratings are shown as they were when the plan was completed, so the summary matches what was signed off even if a rating changed later. The page says so.

### What it shows

- the learner, and the plans covered (status, template, completion or due date) or the framework
- an overview
- every competency covered, in order, with its current rating, the latest judgement (rating, date, assessor) and how many evidence items it has. Competencies without evidence are marked, so gaps stand out.
- the detail for each competency: date, source, evidence URL (printed in full), rating given, assessor and note, and the full feedback
- a review and sign-off block

Untick **Include feedback** at the top of the page to print without assessor feedback. The printout then says that feedback was deliberately left out.

The summary follows the same access and release rules as the report. Viewing it is logged as an *Evidence summary viewed* event.

## Where the evidence link goes

1. The URL stored on the evidence, if there is one (evidence of prior learning, SMS links).
2. Otherwise a link for that activity type:
   - Assignment: the grader, opened on this learner
   - Quiz: the learner's latest finished attempt (or the quiz page)
   - Forum: the learner's posts in that course (the summary also lists each post, see below)
   - Database: the learner's latest entry (or the database page)
   - Anything else: the activity page

The target page always does its own permission check.

## Who sees which rows

Custom reports don't filter rows by permission on their own, so the data source adds this rule. A viewer sees a row if:

- they have `moodle/competency:usercompetencyview` at system level (managers, admins), or
- the evidence is about them, or
- the evidence came from a course where they have `moodle/competency:usercompetencyview` (teachers by default), or
- they have that capability in the learner's user context (mentor/supervisor roles).

Evidence of prior learning sits in the learner's user context. Course teachers therefore don't see it unless they also hold a user-context role. This matches core Moodle.

## Feedback and release

Feedback comes from the gradebook (`grade_grades.feedback`). It counts as **released** when the grade item and grade aren't hidden (or their hidden-until date has passed), and, for assignments that use marking workflow, the state is "released".

- Learners, and anyone else without the capabilities below, see **Pending release** until the feedback is released.
- Users with `moodle/grade:viewhidden`, or `mod/assign:grade` for assignments, see the feedback with a **Not released to student** label.

The gradebook only stores a learner's *current* feedback. It is shown against the latest evidence from each activity. Earlier rows from that activity show **Superseded by a later attempt**, so old evidence never displays newer feedback.

## Test data

A seed script and a full test-environment checklist live in the separate **evidencereporter-devtools** repository, so nothing that creates or deletes users ships with the plugin.

## Seeing the SQL

`cli/show_sql.php` prints the SQL a custom report runs, as a chosen user, without running it. It works for any custom report.

```
php report/evidencereporter/cli/show_sql.php --list
php report/evidencereporter/cli/show_sql.php --id=3 --user=er_teacher_elearn
php report/evidencereporter/cli/show_sql.php --id=3 --user=er_teacher_elearn --inline > report.sql
```

`--inline` fills in the parameter values so the output can be pasted straight into a SQL client.

## Tests

```
vendor/bin/phpunit public/report/evidencereporter/tests/reportbuilder/datasource/evidence_test.php
```

The tests cover default content, row access (teacher / learner / unrelated user), feedback release, superseded feedback, assessor fallback, evidence links, and a stress test of every column, aggregation and condition. Behat features in `tests/behat` cover creating the report and row access in the browser.

CI runs on every push (GitHub Actions, moodle-plugin-ci): code checks, PHPUnit and Behat on Moodle 4.5, 5.1 and 5.2 with PostgreSQL and MariaDB.

## Known limitations and next steps

- **Attempts from added sources.** Sources added by other plugins supply links, feedback and evidence pack records, but don't yet appear in the *Assessment attempts* report source, which is a single query over assignments, quizzes and database entries.
- **Deleted users.** When a user is deleted, Moodle deletes their competency evidence, so their rows disappear from this report. Given the two-year retention requirement, suspend accounts rather than delete them.
- **Summary view** (one row per learner × competency): this can be built now with Report Builder aggregation. A ready-made report template is planned.

## Licence

Copyright 2026 Daniel Maloney. Licensed under the GNU GPL v3 or later; see LICENSE.
