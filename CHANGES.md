# Changelog

## 0.89.0 (2027-01-02)
- **Every PDF has the same header and footer on every page.** The logo, organisation name and header text are at the top,
  and the footer text and page number ("Page 2 of 6") at the bottom. Before, the logo and text were only on the first page
  and the footer text only after the last line. Covers assessor guides, evidence packs and attempt records, mapping
  matrices and validation reports.
- Choosing PDF when downloading the validation schedule, improvement register, export register or an SMS reconciliation
  gives the same header and footer, a title, and wider columns for longer text.
- Assessor guides: headings such as *Sign-off* stay with the box below them, and boxes aren't split across two pages. Guides
  for other activities no longer say "quiz" about the description and grade to pass.
- Ticks show in the mapping matrix PDF (they came out as an empty box).

## 0.88.1 (2027-01-02)
- **Map tasks to competencies:** each task's label can be changed, e.g. to Part A or Question 1. It starts as Task 1,
  Task 2 and so on, and new ones carry on from the last (Part B after Part A). The matrix, assessor guide and Mapping
  tracker show it. Two tasks can't have the same one.
- The page shows the assignment's activity instructions, if it has any, and sets each task out in its own box.

## 0.88.0 (2027-01-02)
- **Map an assignment's tasks to competencies.** On an assignment, **More > Map tasks to competencies** lists its tasks
  and the competencies each one shows, the way quiz questions and checklist items are mapped. Saving links the assignment
  to them too, so there's no need to add them in its settings (with PC matrix feedback, set to *Do nothing*, as the matrix
  records the evidence itself). Only the lowest-level competencies are offered.
- **Flagged when the two don't match:** a task mapped to a competency the assignment isn't linked to, a linked competency
  no task shows, or a task with none. Shown on that page, in the mapping matrix, the blank assessor guide's review notes
  and the pre-use review. Assignments without tasks aren't affected.
- The mapping matrix shows "Task 2" in the assignment's column. The blank assessor guide lists the tasks and what each one
  shows, and names the tasks beside each criterion.
- Task mappings come across in a backup and restore, and the Rollover check compares them with the original. Changing
  them after a pre-use review flags the tool as changed.
- The assignment is still marked as a whole. An assignment locked against changes can't be mapped either.

## 0.87.0 (2027-01-01)
- **Criteria show their full wording, from the competency's description**, in the mapping matrix (page, PDF and downloads),
  the evidence summary, evidence packs and the blank assessor guide. Before, they showed the title, which is often cut off
  with "…". If the description doesn't give the item's number, it's added from the title. With no description, the title
  is shown. Units keep their title. Review notes and one-line lists of criteria still use titles.
- **Sub-points don't repeat their parent.** When a sub-point's description gives its parent's wording in brackets, the
  brackets are left out where the parent is listed too. When a parent's description lists its sub-points, the list
  becomes "(see sub-points)", as long as it's exactly the sub-points shown.

## 0.86.1 (2026-12-31)
- **The note about example text goes once it's all replaced.** In Assessment tool details, it stayed until the activity was
  saved, even with no example text left. It now also shows when you reopen an activity that was saved with example text
  still in it.

## 0.86.0 (2026-12-30)
- **Held grades are released group by group.** In activities with separate groups, each group's grades and feedback are
  released once RA and LLN are recorded for everyone in that group, so one assessor no longer waits for another. The RA
  and LLN page and the Grades held badge show what applies to the learners you're looking at. New setting **Release held
  grades group by group** (on by default); without separate groups, everyone still waits for everyone.
- **Fixed: assessments built before learners were enrolled were never held as a whole.** With nobody to record, they
  counted as released, so learners' grades were only held one by one. They're now held when learners join. On upgrade,
  assessments with no grades yet are checked again.
- The Grades held badge on a learner's own RA and LLN page shows only when that learner's grade is held.

## 0.85.1 (2026-12-23)
- **Fixed: rubric and marking guide results for assignments were missing from evidence packs.** The attempt record now
  shows every criterion with its level or score and the marker's remark, for each attempt and each learner in a group.
  With more than one marker, it shows each one's own.
- **Fixed: results disappeared when a rubric or marking guide was changed after marking**, for forums too. They still
  show, with a note that the wording may have changed.

## 0.85.0 (2026-12-23)
- **Flag when nobody who validated was independent (Australian VET).** When everyone on an after-assessment validation
  designed, delivered or assessed the training (as they declared, or because they made a sampled judgement), the record
  shows a strong warning citing Outcome Standard 1.5, again when it's finalised, and in the "Ready to finalise" email.
  It isn't blocked. The flag stays on the validation log, the report and the compliance dashboard (amber). Other sectors
  keep the ordinary warning, and pre-use reviews aren't flagged.
- Independence warnings are left out of the pre-use review report in learners' evidence packs.
- **Add validator shows their currency.** Choosing someone shows their credentials, whether their currency is up to date
  and any part they had in the sample, beside the box. The validators table shows each one's currency while it's a draft.

## 0.84.0 (2026-12-23)
- **Validators judge the sample themselves.** On a validation made from a sample, validators with a Moodle login now open
  each sampled judgement's evidence, agree or disagree, and suggest findings in My validations, as they already could for
  a pre-use review. Validators share one set of judgements; each shows who entered it and when, on the page and in the
  report. Two people working at once don't undo each other's.
- **Validators are asked to do the work first, then to confirm.** Being added sends "You've been asked to validate" (a new
  email, editable like the others). "Please confirm" now goes once every check or judgement has an answer.
- **Fixed: a validation could be confirmed with nothing judged**, and its recorder was then told it was ready to finalise.
  A validator can confirm, or have it recorded for them, only once everything has an answer. A signed review sheet with
  unanswered checks is imported without the confirmation.
- **Table headings stay on screen.** On observation grids, the marking page, mapping matrix, Sign off units and the other
  wide tables, the heading row stays when scrolling down and the first column when scrolling across.
- **Fixed: a PC matrix's results weren't in the attempt record.** Evidence packs now show what assignment feedback plugins
  other than comments and files recorded for each attempt: for the PC matrix, every criterion's result (Not yet as well as
  Met), files and comment.

## 0.83.0 (2026-12-23)
- **Fixed: learners had no way to reach Appeals or Work placements.** Both were only in the course's Reports menu, which
  learners can't open. Learners now have **Appeals** in the course menu (in courses that deliver units), and **Work
  placements** once they have a placement there. Staff still find them under Reports.
- **Higher education wording throughout.** With the Higher education profile, pages, menus, emails, downloads and blank
  guides now say student, marker, moderator, moderation and Achieved, with no RTO, ASQA or vocational standards. Course
  pages follow the profile of the course's frameworks; site pages follow the site's. The top level of a framework is
  called a **unit of study** (it was "learning outcome"). Each higher education string is the usual one with `_highered`
  on the end, so any of them can be changed in Moodle's language customisation.
- Menu items that don't apply are gone: SMS reconciliation without the Australian VET profile, and RA and LLN defaults
  (and their line in the Rollover check) where reasonable adjustments aren't recorded.
- Completed sample registers and review workbooks can be imported whichever profile's wording they were made with.
- **Fixed: "Resubmit" for an assessment with no attempts left.** Learners now see **No attempts left** (My progress 0.1.2).

## 0.82.0 (2026-12-23)
- **Multiple markers (Moodle 5.2 and later).** The evidence summary and attempt record show each marker, their own mark and
  its date, and how the final grade was worked out (average, highest, or set by hand). A marker taken off the learner
  after marking still shows. Only staff see the separate marks; staff name redaction applies.
- The marking page shows "1 of 2 markers done". Work a marker has already given their mark for no longer counts as waiting
  for them on the marking page, Marking nudge or daily summary; it still counts for the other marker.
- Every marker counts as having assessed the learner: none of them can review an appeal against the result, and a
  validator who gave one of the marks is flagged as not independent.
- **Pre-use review: each learner's contribution to a group assignment.** The review (and its workbook, report and the
  assessor guide's review notes) warns when nothing shows what each learner did. Either fill in the new tool detail, How
  each learner's contribution is judged, or have an assessment of every unit here that each learner does on their own.
- The review and assessor guide show the number of markers and how the grade is worked out.
- **Fixed:** when every learner in a group has to submit, a learner who had was shown as waiting to be marked before the
  rest of the group submitted. They now show as waiting for the group. A learner who joined a group after it submitted
  shows as submitted.

## 0.81.0 (2026-12-23)
- **Group assignments: the group's work is now in evidence packs.** Moodle keeps files and online text submitted in
  groups against the group, and they were left out of every learner's pack without saying so. They're now in the pack of
  every learner in the group, and so in bulk downloads, sample downloads, audit packs and course archives.
- The attempt record and evidence summary show the group, the grouping and the other learners in it. Moodle doesn't
  record who was in a group when it submitted, so a learner who joined afterwards, or whose group's submission can't be
  found, is flagged to check.
- Redacting names now covers the other learners in the group, in generated text, file names and the members list (as
  their references). As before, what's inside uploaded files isn't changed.
- Similarity results show for group submissions.
- **Archives made before this version** of courses with group assignments are flagged, with a button to archive them again
  (the old ones are kept). Until then they don't count as complete if the course is deleted. Unfinished ones have every
  learner's packs made again. Packs already downloaded aren't changed: download them again if they covered a group
  assignment.

## 0.80.0 (2026-12-23)
- **Big course archives are safer.** An archive now has a status: being made, complete or incomplete. If the background
  task is interrupted, the next try carries on where it stopped instead of starting a second archive. Learners whose
  evidence couldn't be included are tried again each night (up to 5 times) or with Try again. Only a complete archive
  counts when a course is deleted.
- **Whole-archive downloads are prepared in the background** and split into parts by size (setting: 2 GB). One learner's
  evidence is never split. Every part has the full index, which says which part each learner is in. Parts are listed on
  the archive's page, logged in the export register, only available to whoever asked, and deleted after 7 days (the
  archive itself stays). One learner's file still downloads straight away.
- **Less server disk space needed**: temporary files are cleared after each learner, not when the whole course is done.
- **Emails** (editable): archive ready, archive incomplete (for automatic archives, to the compliance managers) and
  archive download ready.
- A download part is no longer made with a learner's file quietly left out if that file can't be read.
- Upgrade: existing archives that were interrupted, or had errors, are marked incomplete and tried again.

## 0.79.0 (2026-12-23)
- **Validators make their own independence declaration.** Someone with an account declares it in My validations: any part
  they had in designing, delivering or assessing the training, whether they're from outside the RTO, and that they'll
  judge it fairly. Whoever adds them can no longer tick it for them; any involvement entered when adding them is the
  starting point. They declare before they can confirm, and can change it until the record is finalised.
- For validators from outside without an account, the declaration is still recorded when adding them.
- The validation log shows who still has to declare, and My validations lists each declaration.
- The "Ready to finalise" email now waits for every validator's declaration as well as their confirmation.
- The email to a new validator asks for the declaration first. If you've edited that email, update your wording.
- Declarations already recorded stay as they are; a validator can redo theirs while the record is a draft.

## 0.78.0 (2026-12-23)
- **Confirmed coverage in the mapping matrix.** Items the Mapping tracker (0.6.0 or later) has confirmed as covered
  although below their target (for example PE1 "on at least 3 occasions" covered by three checklist items) show
  "Confirmed covered by ... on ...: why" under the item, in the matrix page, its PDF and CSV/Excel, and so in the unit's
  audit pack.

## 0.77.1 (2026-12-23)
- **Compliance dashboard no longer times out on big categories (or the top level).** The list now uses each unit's
  summary, cached for 30 minutes; units not yet checked are checked a few at a time (about 15 seconds a page load) and
  the page carries on by itself until all are done, showing what's ready meanwhile. "Checked at" time and a Refresh now
  button. The unit page checks just that unit (and refreshes its summary); unit audit packs build just that unit.
- **10 units to a page** by default (10, 25, 50, 100 or all, remembered), with a paging bar.
- **Sorting**: click a column heading (light, unit, qualification, tools, mapping, validation, assessors, actions,
  appeals, learners) to sort; again to reverse.
- **Filters**: light, problem (tools not reviewed or changed, mapping gaps, validation due, credentials, actions,
  appeals, no tools), qualification (when the category chosen holds several) and a unit or course search.
- Bigger qualification picker with a Show button; the links to the schedule, validation log and so on are now buttons;
  an Open appeals tile; a Qualification column when more than one is shown.

## 0.77.0 (2026-12-22)
- **Pre-use reviews carry over at rollover.** A restored (or duplicated) activity remembers the one it was copied from
  (same site only). With no review of its own, it carries that activity's latest pre-use review, checked against the
  copy's own instructions, grade, rubric or marking guide and competencies: unchanged, it stays reviewed ("carried over
  from ..."); changed, it shows as changed since the review and the usual tool-changed emails go out. Copies of copies
  carry the first review. Carried copies aren't reported as new unreviewed assessments; the compliance dashboard lists
  the carried review with the unit's records.
- **Checklist item mappings** now come across with backup and restore, pointing at the restored items.
- **Rollover check** (course navigation, for course editors): every assessment linked to a unit, the activity it was
  copied from, and whether its tool details, pre-use review, competency links and checklist mappings came across
  (compared with the original), plus the course's RA and LLN default; OK, Check or Missing.
- **Course archives** (Site administration > Reports > Course archives): every learner's evidence packs for the units a
  course delivers, one file per learner, stored at site level so they survive the course being deleted. Made
  automatically a set number of days after a course ends (settings: on by default, 30 days; only courses ending after
  this version is installed), or on request (for example before deleting a course). Kept at least 7 years (setting);
  can't be deleted before. Download whole (with an index and README, logged in the export register) or one learner's
  file. Learners with ended enrolments are included.
- **Deleted without an archive**: when a course with unit results is deleted and has no archive, compliance managers
  are emailed (editable email). Archives of deleted courses are marked.
- New capability report/evidencereporter:archives (managers, site level). Tables report_evidencereporter_orig, arc and
  arcu (upgrade 2027012700); privacy export (a learner's own file only), removal of a learner's file, anonymising who
  made an archive.

## 0.76.0 (2026-12-22)
- **Assessment appeals** (course navigation: Appeals). A learner lodges an appeal against an assessment decision
  and/or a unit result, with their grounds; staff can lodge one for a learner. The decision as it stood (grade or
  rating), who made it and when are kept with the appeal, and the outcome is due a set number of days later (setting:
  Days to decide an appeal, default 21; changeable per appeal).
- **Independent reviewer.** Staff who manage appeals assign a reviewer from the course's assessors; the assessor who
  made the decision (and the learner) can't be chosen, and the assessor can never record the outcome.
- **Outcome.** The reviewer records Upheld or Not upheld, the reasons and what happens next (for example reassessment
  by another assessor); the learner is emailed and the time they were told is kept. Appeals can be withdrawn while open
  (with a note), and a decided appeal can be recorded as referred for independent review (to whom, when).
- **Emails** (editable): Appeal lodged (compliance managers and staff who manage appeals in the course), Appeal to
  review (the reviewer), Appeal outcome (the learner). The daily summary lists appeals needing a reviewer, due within a
  week or overdue.
- **Compliance dashboard**: an Appeals check per unit (open amber, overdue red), the unit's appeals on its page and an
  Appeals CSV in the unit audit pack (lodged, decision, status, due, decided, days taken).
- **Evidence packs** have an Appeals folder with the learner's appeals and outcomes (staff and learner names hidden
  when asked).
- New capabilities report/evidencereporter:appeals (editing teachers, managers) and report/evidencereporter:lodgeappeal
  (students). Table report_evidencereporter_apl (upgrade 2027012600); privacy export, delete and anonymise; deleted
  with the course.

## 0.75.0 (2026-12-22)
- **Work placements** (course navigation: Work placements). Staff set up each learner's placement: the workplace,
  the supervisor (name, position, phone and the email address the sign-off link goes to), dates and the hours required
  (for example 400). Only staff can set or change the supervisor's email, so a learner can't send the link to
  themselves.
- **Logging hours.** The learner (or staff) logs each shift or day: the date, the hours (7.5 or 7:30) and what they
  did. Hours can be changed or deleted until the supervisor confirms them.
- **The supervisor's link.** Email the supervisor a link (or copy it, shown once) that opens one page for this learner's
  placement only, with no Moodle account and nothing else on the site. They confirm each day's hours (correcting them
  if needed) or query them with a comment, can write a report on the learner, type their name and tick a declaration.
  Each sign-off is kept with the name typed, the address the link went to, the time, IP address, browser and a SHA-256
  fingerprint of what was signed; confirmed hours are locked and the page flags a sign-off that no longer matches.
  Queried hours go back to the learner and return to the supervisor when fixed. Links work for 30 days (setting:
  Supervisor links work for), only a hash of the link is stored, a new link stops the old one, staff can stop a link,
  and changing the supervisor's email stops it too.
- **Verification.** The supervisor collects supplementary evidence; the assessor records how they verified the
  supervisor and the hours (for example a phone call), with their name and date.
- **Progress** per learner: hours confirmed against hours required with a progress bar, hours waiting and queried, the
  link's state and when it was last opened, and verification.
- **Evidence packs** have a Work placements folder: a PDF per placement with its details, every entry, each sign-off
  (report, declaration, where it was signed from, fingerprint check) and the verification. Supervisor names and email
  are hidden with staff names, and the learner's name is taken out of free text when names are hidden.
- **Editable email**: Workplace supervisor's sign-off link (Emails page).
- New capabilities report/evidencereporter:placements (teachers, managers) and report/evidencereporter:logplacement
  (students). Tables report_evidencereporter_plc, plce and plcs (upgrade 2027012500); privacy export, delete and
  anonymise; deleted with the course.

## 0.74.0 (2026-12-22)
- **Compliance dashboard** (Site administration > Reports; validate capability). Choose a qualification (course
  category) and every unit it delivers is listed with a red (Fix), amber (Check) or green (OK) light and why: tools
  without a current pre-use review, criteria not assessed (mapping gaps), validation overdue, due soon or never done,
  assessors without current credentials, open and overdue improvement actions, tools changed since the last validation.
  Tiles across the top total them; filter to units to fix or check.
- **A unit's page** pulls everything together: the checks; its tools with their pre-use review, assessor guide and
  review; mapping matrix per course; validations and pre-use reviews; its line in the validation schedule; assessors
  and their credentials; open improvement actions; and its learners (Competent, Not yet competent, In progress, Not
  started) with their evidence summary and pack for the unit.
- **Download the unit's audit pack**: one ZIP with an index of the checks and files, the mapping matrix, a blank
  assessor guide per tool, pre-use reviews and validation reports with supporting documents, the schedule line,
  assessors and credentials, improvement actions and learners' results; learner names can be hidden. Recorded in the
  export register as a Unit audit pack.
- **Make learners' evidence packs for the unit** (all, or only Competent, Not yet competent and so on), made in the
  background and collected in Bulk evidence downloads.
- **Find a learner** by name, email or ID number: every unit in the qualification with its status, assessments, and
  their evidence summary and pack per unit or for everything.

## 0.73.0 (2026-12-22)
- **Rows and columns.** Observing a group now has three layouts, remembered for each user: **Learners down the side**
  (as before), **Items down the side** (learners across the top), and **One item at a time** (the item's full wording,
  then every learner under it with big Yes and No buttons, a comment box and Absent; Previous, Next and a list to jump
  to an item; **Yes for everyone present**). On a phone it opens in One item at a time until you choose.
- **Moodle app.** An **Observe learners** tab in courses where you can observe on a checklist: each checklist's
  progress, sessions in progress, and starting a session for a group or one learner (date and setting). In a session,
  one item at a time with big Yes and No buttons for every learner, comments, Absent and Yes for everyone present; or
  one learner with every item and their overall comments. Finish asks for the assessor's declaration. Needs the site's
  mobile web services on (Site administration > Mobile app > Mobile settings). New web services
  report_evidencereporter_observe_start and report_evidencereporter_observe_update.
- Item headings in the grid show the item's full wording instead of being cut off, and an item that starts with its own
  number ("1. Recognises...") isn't numbered twice. The headings row only shows when the checklist has headings.

## 0.72.0 (2026-12-22)
- **Observe learners on a checklist**, without changing the Checklist plugin (checklist's More menu, the marking page,
  or the Marking nudge block). Start a session for a group (or all learners) or one learner, with the date, setting
  and observer.
  - **Group grid:** learners down the side, items across the top under the checklist's headings. Tap a cell to cycle
    not marked, Yes, No. Tap an item to mark it Yes for everyone present, or a learner's name for all their items (tap
    again to clear). Tick **Absent** and bulk marks skip them. A pale tick shows an item seen on an earlier occasion.
  - **One-learner view:** big Yes and No buttons, a comment on each item, the criteria each item is mapped to, and
    **Overall comments** on the learner's performance. Previous and next learner in a group session.
  - **Saved as you tap**, one request after another; a failed save is shown on the cell.
  - The checklist's own marks, comments, grade and completion are updated. An item stays Yes once seen on any
    occasion: a later No is kept in the session's record but doesn't wipe it. Locked Yes marks and items the checklist
    ticks itself are left alone.
  - **Finish** with the assessor's declaration; reopen to correct; discard a session with nothing in it.
- **Observation occasions** (date, setting, observer, items marked Yes and No, comments and overall comments) appear
  in the checklist's feedback, the evidence pack's checklist record and the summary's checklist items.
- Marking page: an **Observe** link on checklists, and a count of **observations to finish** (learners started but not
  finished).
- Privacy: observation sessions are exported and deleted.

## 0.68.1 (2027-01-18)
- Pre-use review: the tool details beside each check (conditions, resources, instructions for the assessor,
  reasonable adjustment guidance) are shown in full with their line breaks, on the page and in the PDF, instead of cut
  at 300 characters.

## 0.68.0 (2027-01-18)
- Changes after a pre-use review are noticed: finalising a review keeps fingerprints of the tool's instructions, grade
  settings (type, scale, grade to pass), grading method with its rubric or marking guide, and linked competencies. If
  any change without a new version, the tool's status becomes "changed since" (summaries, packs, the schedule's
  unreviewed count, the review page and its PDF), and the compliance managers, the reviewers and the course's editing
  teachers are emailed once per change, with who last saved the rubric or guide. An assessment added to a course that
  has started, with no pre-use review, is emailed the same way.
- Your-turn emails (sent straight away): "This tool is ready: ask for its pre-use review" in Assessment tool details
  tells the compliance managers; finalising the review tells whoever asked and the course's editing teachers (approved,
  or the checks not met); every validator confirmed tells whoever is recording the validation; an action given to
  someone (finalised validation or pre-use review, or the improvement register) tells them.
- Daily summary email, one per person: marking past the amber and red thresholds and units ready to sign off
  (assessors), unit results recorded since the last summary (reconcile capability), tools without a current pre-use
  review in courses starting within 30 days or running and units whose validation is overdue or due soon (compliance
  managers), and actions due within a week or overdue (owners). Each line once per state; overdue ones weekly.
- Three message providers (handoff, toolchanged, dailysummary), all on by default by email; people can change them in
  their notification preferences.

## 0.67.0 (2027-01-17)
- Competency rules (course and category menus; moodle/competency:coursecompetencyconfigure): counts of course
  competency and activity link rules by outcome, and "Set all to Do nothing" for the course, or every course in the
  category and its subcategories, with activity links as an option (off by default). Moodle makes every link Attach evidence, which
  adds a "course completed" or "activity completed" note to learners' evidence; the assessor makes the judgements here.
- New setting New competency rules (default: course competencies only; activity links can be included): a task every
  5 minutes sets links added since the setting was turned on to Do nothing. Activity links stay at Attach evidence by
  default (the design rule: activities attach evidence, the assessor rates). Links changed on purpose after they were made, and links
  made before, are left alone.

## 0.66.0 (2027-01-16)
- Add to a competency framework (Site administration > Competencies): upload a framework CSV in the Import competency
  framework format and add only the competencies the chosen framework doesn't have yet, matched by ID number. For a
  new elective or a training package update when the framework is already linked to courses, activities and learning
  plan templates (Moodle's own import always makes a new framework). A preview shows what will be added, what's
  already there, what's there under a different name or parent (left as it is) and what can't be added (no parent,
  duplicate ID number, wrong framework). Parents are added before their children whatever the file's order. Nothing
  already in the framework is changed, moved or deleted. Needs moodle/competency:competencymanage.

## 0.65.0 (2027-01-15)
- Blank assessor guides for every activity Evidence Reporter reads evidence from, not just quizzes: assignments,
  forums, checklists, workshops, databases, H5P, SCORM and attendance. Each has the tool details, units, blank learner
  details, instructions with the activity's own settings (submission types, dates, attempts, grade to pass or scale),
  reasonable adjustment, then how it's judged: the PC matrix with Met / Not yet boxes (assignments with PC matrix on),
  the rubric or marking guide, the checklist items or the workshop assessment form, and the linked criteria with
  Satisfactory / Not satisfactory boxes. Then evidence collected, an outcome row per attempt, feedback and sign-off.
- The guide's review notes, the download link in Assessment tool details, the activity's More menu, pre-use review and
  evidence packs now cover these activities too. New review notes: no grade, empty PC matrix, checklist with no items.

## 0.64.0 (2027-01-14)
- Validation sampling: "Make sure the sample includes" every assessor, every result, every mark band, every course,
  single and multiple attempts (first-time and resubmitted), judgements with and without reasonable adjustments or
  LLN support, both RPL and delivery, and every group of learners. One judgement is picked at random for each value,
  preferring judgements that cover several at once; the rest of the sample is drawn as before. If covering
  everything needs more than the size asked for, the sample grows, and the sampling record says so. The record lists
  each value covered and anything the judgements have none of (e.g. no RPL); the register's How drawn column says
  what each judgement was drawn to cover. Still reproducible from the draw code.
- A swap replaces a judgement drawn to cover something with one covering as much of the same as possible.
- Tables: samp.coverage and sitem.covers (upgrade 2027011400). Privacy: assessor names in them are anonymised.

## 0.63.1 (2027-01-13)
- Download sample register (CSV) on a validation, with or without learner names: the same file as in the sample
  download, for a validator who reviews the evidence in Moodle or needs a fresh copy. Logged in the export register.

## 0.63.0 (2027-01-13)
- Import validator findings: upload the sample register from a sample download after the validator has filled in
  Validator findings and Judgement confirmed? (Y/N). Rows are matched by their number in the register and checked
  against the unit. Y becomes Agree (Agree with notes when there's a finding); N becomes Disagree and needs a finding.
  A preview shows what each row will add or change, and why any row can't be imported, before anything is saved.
  Comma, semicolon or tab separated; with or without a BOM. The imported file is kept with the validation.
- Importing changes the judgements, so validators who already confirmed confirm again.

## 0.62.0 (2027-01-12)
- Validators confirm the validation log themselves: "I confirm that I took part in this validation and that the record
  is accurate", saved with their name and the date and time. Validators with an account are notified and confirm on
  the new My validations page (from their profile), which shows the full record; they don't need to be able to record
  validations. For an external validator, someone who records validations records the confirmation for them with a
  note saying how they confirmed and any file, such as a signed report.
- A change to the judgements, checks, findings, actions or summary after a validator confirmed means they confirm
  again. Another validator joining, declaring or confirming doesn't.
- Finalise waits until every validator has confirmed. Confirmations are part of the finalised fingerprint and are
  shown in the validators table and the validation report PDF.
- Table report_evidencereporter_valr: confirmed, timeconfirmed, confirmedby, confirmhash, confirmnote (upgrade
  2027011200). Privacy: confirmations exported and anonymised.

## 0.61.1 (2027-01-11)
- Learner progress: a unit only reads "Being marked" once every linked task is submitted; with tasks still to do it
  reads In progress. Unit names no longer repeat the unit code when the competency short name starts with it.

## 0.61.0 (2027-01-11)
- **Learner progress for learners** (`\report_evidencereporter\local\learner_progress`): each unit of a course with
  a plain status (Resubmit, Not started, In progress, Being marked, Not yet competent, Competent) and the assessments
  behind it, for the new *My progress* block. Results the learner can't see yet (held, hidden or not released) show
  as Being marked, never as a pass or fail.

## 0.60.0 (2027-01-10)
- **Learner progress** report source: one row per learner and course with units achieved, time elapsed, last evidence
  and last visit, and a progress status (Overdue, Not started, Inactive, Behind, On track, Complete) to filter and
  schedule. Settings: days before Inactive (30), points before Behind (25).

## 0.59.0 (2027-01-09)
- **Mapping matrix** (course navigation): per unit, every element and criterion against every assessment task, from
  activity competency links and Question competencies' question mappings (Q3, Q7…). Gaps (criteria no task assesses)
  highlighted and counted; tool versions in the column headings; an Assessment tasks table with each task's
  instructions and conditions. Download as landscape PDF, CSV, Excel and more.

## 0.58.0 (2027-01-08)
- **RPL not granted** (AVETMISS 52): a unit rated not competent in an RPL course was reported as 30; it's now 52
  (VET Information Standard: Unsuccessful completion, Recognition of prior learning).
- **Credit transfer** (AVETMISS 60): new *Credit transfer* page, from Sign off units. Record units a learner already
  holds (issuer, date achieved, how verified, note); each is rated Competent with the details as its note, shows on the
  evidence summary and in packs, and is reported as credit transfer in Unit results for SMS (VET Information Standard:
  Credit transfer applied, assessment type Not applicable), the status change log and SMS reconciliation.
- Own codes: set codes for Credit transfer and RPL not granted too.

## 0.57.1 (2027-01-07)
- **SMS reconciliation guidance for any SMS**: *How to get the file from your SMS* on the page explains the custom
  report to build in any student management system (Learner ID, Unit code, Outcome, Date), what to check before the
  first run, and what to do if the SMS can't rename columns or uses its own codes; plus a template file to download.

## 0.57.0 (2027-01-07)
- **SMS reconciliation** (Site administration > Reports > SMS reconciliation): upload a unit results file from the
  student management system (AVETMISS NAT00120 as CSV, VETtrak, aXcelerate and the like) and compare it with Moodle's
  unit results, learner by learner and unit by unit. Flags results in the SMS without a Moodle rating, different
  results, ratings not yet in the SMS, and learners or units Moodle doesn't know. Columns found from their headings;
  learners matched by ID number, username, email or a custom profile field; codes compared under the site's reporting
  standard. Each run logged (who, when, file checksum, totals). New capability report/evidencereporter:reconcile.

## 0.56.0 (2027-01-06)
- **Export register** (Site administration > Reports > Export register): every evidence pack, bulk download and sample
  download is recorded as it's made, with who, when, what it covered, redaction and feedback choices, and the ZIP's
  SHA-256 checksum (and its manifest's). Record who each was sent to; check an uploaded file against the register to
  show it's exactly what was exported; filter and download the register. New capability
  report/evidencereporter:viewexports (managers). Privacy: entries are anonymised, not deleted.

## 0.55.0 (2027-01-05)
- **index.html in every evidence pack**: opens offline in any browser, with the learner and what the pack covers, a
  *Start here* link to the evidence summary, the assessments grouped by unit or criterion, and every file by folder
  with its SHA-256 checksum. Relative links only, no outside assets; redaction applies. The README points to it.

## 0.54.0 (2027-01-04)
- **Validation records in sample downloads**: a *Validation records* folder with the validation report (PDF) of each
  validation made from the sample, the latest finalised validation of each sampled unit from other samples (learners
  hidden), and the latest finalised pre-use review of each assessment tool for those units, plus a list showing what
  each covers, its status, when it was finalised and whether its fingerprint still matches. Option *Include
  validation records*, on by default.

## 0.53.0 (2027-01-03)
- **Change history** (tamper evidence): beside each assessment in the evidence summary, staff who can see all grades
  open every change to the learner's grade and feedback (when, who, what changed, before and after), from the
  gradebook's own history, and the competency evidence log for the units it assesses.
- Changes made **after the unit was signed off** are highlighted and counted, so each can be checked for a reason.
- A warning when *Grade history lifetime* deletes history: set it to Never delete history for audits.
- **Evidence packs** include *Change history.pdf* in each assessment's folder (setting *Change history in packs*, on
  by default), redacted like the rest of the pack, without feedback when the pack leaves feedback out.

## 0.52.0 (2027-01-02)
- **Continuous improvement register** (*Site administration → Reports → Continuous improvement register*, Outcome
  Standard 4.4): every improvement in one place. Improvements raised from learner feedback, complaints and appeals,
  industry and employers, trainers and staff, and internal audits are kept in the register; actions agreed in
  validations and pre-use reviews are read live from the validation log, so they're recorded once.
- Each improvement has what was found, the action, who's responsible and when it's due, and what it's about (an
  assessment or a course). Close it with what was done, then record **whether it worked** (Yes, No, Too early to
  tell) and how you know. Filters: Open, Overdue, Closed still to review, Closed, All; by source. Download in any
  format.
- **Raise an improvement** from the Assessment feedback report, beside each assessment: the register opens with the
  assessment and source filled in.
- New capability *Keep the continuous improvement register* (managers by default, site level).

## 0.51.0 (2027-01-01)
- **Validation report (PDF)**: *Download report (PDF)* on any validation or pre-use review in the validation log. One
  document with what was validated (sample and draw code, or the tool and version reviewed), the validators with their
  credentials, involvement and declarations, independence warnings, each sampled judgement or each check with the tool
  facts as kept, the summary, findings and actions (with closure notes), and the sign-off with the full SHA-256
  fingerprint and whether it still matches. Drafts are marked as not signed off. Generous space between sections.
- *Download with learner names hidden* for validations after assessment: sampled learners show as Learner 1, 2...
- **Evidence packs** include each assessment's latest signed-off pre-use review report in its folder (setting
  *Pre-use reviews in evidence packs*, on by default). Validations after assessment aren't added to learners' packs:
  they name other learners.

## 0.50.0 (2026-12-31)
- **Validation schedule** (*Site administration → Reports → Validation schedule*): every unit delivered in a
  qualification category, with the data that bears on its validation risk shown first: when it was last validated
  (linked to the validation) and how many judgements the validators disagreed with; its assessment tools, how many
  have no current pre-use review, and how many are new or changed since the last validation; and the Not satisfactory
  rate over the last 12 months.
- The manager rates each unit **High, Medium or Low** beside that data, with a reason. Every rating is kept (who, when,
  why); the latest counts.
- **Next due**: 1, 2 or 5 years after the last finalised validation for high, medium and low risk (settings; never more
  than 5, which also applies to units not yet rated). Status: Never validated, Overdue, Due soon (within 90 days) or
  On schedule, worst first. Download as CSV, Excel and the other formats.

## 0.49.0 (2026-12-30)
- **Assessment tools in evidence summaries and packs:** a new section lists the assessment tools behind the evidence
  (activities linked to the competencies in the learner's courses), each with its version and its pre-use review from
  the validation log: the date, the reviewers and the version reviewed; *No pre-use review recorded*; or, when the tool
  has a newer version, that the new version isn't reviewed yet. Reviewers count as staff names for redaction.
- Setting under summary sections: *Assessment tools and their pre-use review* (on by default).

## 0.48.0 (2026-12-29)
- **Pre-use reviews** in the validation log (Outcome Standard 1.3): review an assessment tool before learners use it.
  Choose the course and the tool, add reviewers (with independence declarations and warnings, as for validations),
  and answer eight checks against the principles of assessment and rules of evidence: validity, sufficiency,
  authenticity, currency, reliability, fairness, flexibility and assessment conditions.
- Beside each check are **the tool's own facts**, read from the course: the competencies it's linked to, how much of
  each unit it and the course cover, unit criteria nothing in the course covers, criteria only this tool covers, pass
  mark, submission statement, submission types, attempts, marking workflow, tool details (version, review, conditions,
  resources, instructions, adjustment guidance), RA/LLN recording, and the assessor guide's list of what's missing.
- Every No needs a reason. Findings and actions work as for validations. Finalising keeps the facts as they were and
  the version reviewed, inside the fingerprint. When the tool's version changes, the review is flagged as out of date.

## 0.47.0 (2026-12-28)
- **Sign off units** page (course navigation, and from the Marking page's *Ready to sign off*): learners down the side,
  the course's units across, with no elements or criteria. Each cell shows Ready, what it's waiting on (assessments, or
  RA/LLN to record), or the rating already given. Tick units, or *Sign off all ready*, add one note, review, then
  confirm: each is rated Competent through Moodle's own rating, so the evidence trail, learning plans, the status
  change log and SMS reports follow as if rated one at a time.
- Only ready units can be ticked, unless the user has the new capability *Sign off units that aren't ready yet*
  (managers by default). Each one is checked again when confirmed. Not yet competent stays one at a time, through Rate.
- **RPL granted elsewhere**: a unit the learner was rated Competent in through an RPL course (an RPL evidence
  assignment, or the SMS RPL course pattern) shows as *RPL granted* in the unit's own course, on Sign off units and
  the Marking page, linking to the RPL rating. It isn't ready, waiting, counted or signed off again there, so the SMS
  export doesn't report the unit twice.
- Units delivered only through their criteria (the unit itself isn't a course competency) are listed with a button to
  add them to the course, set to Do nothing and not linked to activities.

## 0.46.0 (2026-12-27)
- **Status change log** (Australian VET): each change in a learner's status for a unit in a course is logged when it
  happens, as the VET Information Standard reports it. Registered on enrolment; Commenced on first going into the
  course; Concluded (successful or unsuccessful) on each rating of the unit in the course; Concluded (formal withdrawal)
  or Cancelled when the enrolment is suspended. A background task fills in the log from the history already in Moodle,
  on upgrade and install.
- New report source **Unit status changes**: one row per change, with the student status, status reason, subject
  assessment type, student activity date and when it was recorded.
- **Quarter filter**: Last quarter, This quarter or a chosen quarter (calendar quarters). On Unit status changes, filter
  on **Recorded in quarter** to send each change exactly once, late entries included; on Unit results for SMS, filter on
  **Result date in quarter**. Set as a condition to Last quarter, a scheduled report sends the right quarter every time.
- The privacy provider exports and deletes learners' status changes; a deleted course's changes go with it.

## 0.45.0 (2026-12-26)
- **Reporting standard switch** for Unit results for SMS: *AVETMISS 8 outcome codes*, *VET Information Standard* or
  *My own codes*. Switching changes what the columns contain in every report, download and scheduled report.
- **VET Information Standard columns**: Student status (Registered, Commenced, Concluded, Cancelled), Student status
  reason (Successful completion, Unsuccessful completion, Formal withdrawal, Not applicable), Subject assessment type
  (Standard, Recognition of prior learning) and Student activity date (the date the learner entered that status). With
  the VET Information Standard, the outcome code column shows the status reason.
- **Transition date**: with the VET Information Standard, results dated before the date your RTO moves across keep their
  AVETMISS codes, for the final AVETMISS submission.
- The SMS settings, and the code and VET Information Standard columns, only show when the Australian VET profile is in
  use (for the site or any framework). The plain columns (outcome name, dates, rated by) stay available everywhere.
- Sites that had changed any outcome code move to *My own codes* on upgrade, so their exports don't change.

## 0.44.0 (2026-12-25)
- **Validation log** (*Site administration → Reports → Validation log*): record a validation made from a validation
  sample. Add validators (from this site, with their assessor credentials, or from outside, by name, organisation and
  credentials) with their involvement and an independence declaration; record their judgement of each sampled
  judgement (agree, agree with notes, disagree with a reason); add findings, with an action, owner and due date for each
  improvement; then finalise. Finalising checks nothing is missing, signs the validation off and locks it with a
  SHA-256 fingerprint of its content, so any later change shows. Actions can still be closed after finalising.
- Independence warnings: a validator assessed sampled judgements, can edit a sampled course, or declared they designed
  or delivered the training; and when no validator was uninvolved.
- New capability `report/evidencereporter:validate` (managers by default). The privacy provider exports validators'
  details, judgements and actions, and anonymises people on request while keeping the validation as the RTO's record.

## 0.43.0 (2026-12-24)
- New report source **Unit results for SMS**: one row per learner, unit and course, ready to import into a student
  management system. Columns include the learner's ID number, the qualification code, the unit code, start and end
  dates, the result date, who rated it, and an **outcome code**: RPL granted (51), Competency achieved (20),
  Competency not achieved (30), Withdrawn (40) or Continuing (70), the AVETMISS outcome identifiers.
- New settings under *Student management system (SMS) export*: the code for each outcome (for an SMS with its own
  codes), the date format for SMS exports (05/03/2027, 2027-03-05, 05032027 or 05-03-2027) and which courses count as
  RPL courses (any course with an RPL evidence assignment, plus courses whose short name contains the text you enter).
- Rename columns in the report to match the SMS's import template; the names carry through to downloads and scheduled
  reports.

## 0.42.4 (2026-12-23)
- Attempt record PDFs keep the layout of other submission plugins under *Other submission content*, instead of
  running it together as one paragraph. Tables stay tables (RPL evidence's mapping is one row per criterion, grouped by
  element), lists stay lists, and headings stay headings. Icons, buttons and links to files in this Moodle are left
  out (the files are already in the pack); links elsewhere, such as Cloud Poodll recordings, are still listed.

## 0.42.3 (2026-12-23)
- Fix: downloading the CSV template from a category's *RA and LLN defaults* page failed with "Call to undefined
  function send_file()".

## 0.42.2 (2026-12-23)
- The RA and LLN defaults import now identifies learners by a **username** column, as Moodle's own upload tools do
  (the template uses it). A file can use an **email** or **idnumber** column instead; the column name says which,
  so the "Match the user column by" setting is gone. A file with the old **user** column is refused with a message
  naming the columns to use.

## 0.42.1 (2026-12-23)
- **Download a CSV template** for importing learners' RA and LLN defaults: the column headings (username, ra, radetails,
  lln, llndetails, basis) and one example row with dummy data. The page and the row itself say to delete the example
  row before importing; if it's left in, the import skips it and says why.

## 0.42.0 (2026-12-23)
- **RA and LLN defaults for a course or category.** Set RA and LLN once, for everyone or for individual learners
  (*RA and LLN defaults* in the course's reports and the category's menu). They answer RA and LLN in every assessment
  below until an assessor records something different for an item, so the "not recorded" warnings and grade holds
  clear without ticking every learner in every assessment.
- **Which default applies:** a learner's own default first (course, then each category up to the top), then the
  default for everyone (course, then each category). RA and LLN are worked out separately, so LLN can come from the
  category and RA from the course. A detailed reasonable adjustment for an assessment still beats a default
  "No adjustment needed".
- **Every default needs a basis** (for example "No adjustments identified at enrolment interview"), shown with who set
  it and when, wherever the answer appears: the RA and LLN page, the evidence summary, the pack and sampling.
- **Frozen at marking.** When a learner is graded, the answers that came from a default are written to their record in
  that assessment, with where they came from, so a later change to the default doesn't rewrite what applied when the
  work was judged. Saving the RA and LLN page with a default left unchanged doesn't turn it into the assessor's answer.
- **Import learners' defaults from CSV** (username, ra, radetails, lln, llndetails, basis), e.g. LLN results from the SMS.
- New capability *report/evidencereporter:managedefaults* (editing teachers in their courses, managers anywhere).
  Learners' defaults can touch on disability or health, so only those who can set defaults see them on that page.
- A course's default for everyone is included in course backups (a setting, not learner data); learners' defaults
  aren't. Defaults go when their course or category is deleted. Privacy API covers the new data.
## 0.41.0 (2026-12-22)
- **Bulk downloads over 200 learners are split into parts** instead of being refused. The learner list is taken
  when you ask and divided into downloads of up to 200 (e.g. 700 learners: parts 1 to 4 of 4), each with its own
  index.csv and a README line saying which learners it holds, so no one is missed or included twice even if
  enrolments change while the parts are built. Up to 5,000 learners per request.
- **Group or grouping filter** for course sources: download just one group (e.g. an intake or class), or every group
  in a grouping. Choose the course, then **Show groups**.

## 0.40.0 (2026-12-21)
- **Assessor credentials beside the assessor's name**, from custom user profile fields chosen in the new
  *Assessor credentials* settings (e.g. training and assessment credential, vocational competency, approved
  validator). Shown on the evidence summary (evidence and attempt history), in the evidence pack, and as a new
  *Assessor credentials* column in custom reports. Credentials still show when staff names are redacted, so a
  redacted pack still shows each judgement was made by a credentialed assessor.
- **Currency review warnings:** choose a date profile field holding when each assessor's industry currency is next
  due for review. Evidence recorded after that date is flagged *Currency review overdue on this date*, and assessors
  with no date recorded are flagged *No currency review date recorded*.
- Each profile field's own visibility setting is respected. Nothing shows until fields are chosen.

## 0.39.0 (2026-12-20)
- **"No adjustment needed" and "No LLN support needed" instead of "N/A"**, shown with who recorded it and when, on the
  evidence summary (by assessment and under each unit), in the evidence pack and in sampling. The marking page says
  "RA: none needed".
- **"Not recorded" when the assessor hasn't recorded RA yet.** Previously an assessment with no RA recorded also
  showed "N/A", so it looked the same as one where no adjustment was needed.
- RA recorded as Yes with no details says "Adjustment made (details not recorded)".
- New settings (Reasonable adjustments) to change the wording, e.g. "Discussed with learner: no adjustment needed"
  where assessors ask every learner.
- *Active learning plans* lists the plans in the order they were made (e.g. core, then electives), so editing a plan
  no longer moves it to the top.

## 0.38.0 (2026-12-19)
- **Filter the evidence summary by course.** A *Course* menu beside *Covering* lists the learner's courses with
  evidence for what's covered (those you may see). Choosing one shows the units that course covers (and those above
  them), only the evidence, attempts, records and reasonable adjustments from it, and the ratings given in that
  course, with a note saying so. Printing and the evidence pack follow the same choice; the course is named in the
  learner details and the pack's file name, and in the view and download log entries.

## 0.37.0 (2026-12-18)
- **The evidence pack's PDFs match the new summary look:** a brand-coloured rule under the title and each section
  heading, light table lines, shaded header rows, and each unit opening with a shaded heading strip that stays on the
  same page as its table's header and first row. The colour is the site theme's brand colour. An *Evidence by
  competency* heading now introduces the per-unit detail, as on the page.
- **The sign-off box always stays together on one page**, in the pack and when printing the summary page.
- **More white space between units**, on the page, in print and in the pack.

## 0.36.0 (2026-12-17)
- **A tidier evidence summary.** The controls sit in one panel; the document header has an accent rule and a cleaner
  details table; each section has a ruled heading, with *On this page* links to jump between them; table headers are
  shaded; each competency's evidence is its own card with the rating as a badge and the RA/LLN lines in its footer;
  the sign-off is boxed. Colours follow the site theme. Printing and PDFs keep the badges' colours, keep headings with
  their tables, and let long competencies run across pages without gaps.

## 0.35.1 (2026-12-16)
- On the marking page, a Checklist cell opens that learner's checklist with the comment boxes open, so the assessor
  can update their marks and add comments on one page (it used to open the gradebook's single view).

## 0.35.0 (2026-12-15)
- **Marking for a category:** the all-courses marking overview can be narrowed to a course category (and its
  sub-categories), headed *Marking: <category>*, with a link back to all your courses. Used by Marking nudge 0.3.0 on
  category pages.

## 0.34.0 (2026-12-14)
- **Backup and restore:** an activity's assessment tool details, and the assessment a Feedback activity asks about,
  now go with the activity in course backups, restores, imports and duplicates. A restored survey points at the
  restored copy of its assessment. Learner records (RA and LLN, adjustments, attempt history, release holds) stay with
  the course they were recorded in, so a new intake starts fresh.

## 0.33.0 (2026-12-13)
- **Learner feedback on assessments**, collected with Moodle's Feedback activity (one survey after each assessment).
  A survey's assessment is read from its Restrict access, or chosen under *Feedback on an assessment* in its settings.
- **Learner's record:** "Feedback was offered after X of Y assessments" on the summary and evidence pack. Never
  whether or what the learner answered.
- **Assessment feedback report** (course reports and course category menu; new capability *See learner feedback on
  assessments, collated*): response rates, each question combined across surveys (averages against the scale, answer
  spread in scale order, comments in no particular order), by course, unit or category; no names; results from too
  few responses hidden (new setting *Fewest responses shown*, default 5); CSV download.

## 0.32.1 (2026-12-12)
- Links on the marking page, the all-courses overview, the before-marking checklist and the before-marking warnings open
  in a new tab, so markers keep their place. The *Check before marking* switch, *Let the editing teachers know* and
  *Back to marking* stay in the same tab.

## 0.32.0 (2026-12-12)
- **One place for RA:** the activity menu has **RA and LLN** only. A detailed reasonable adjustment already recorded for
  a learner counts as RA: Yes there, shown with its details and not asked for again; *Detailed reasonable adjustments*
  (reason and approver) is linked at the foot of the page. Moodle's overrides and extensions show as a hint under RA
  details until RA is answered. The marking page's RA links open RA and LLN, and cells show *RA/LLN to record* until
  done.
- **RA and LLN details columns** are the same width.
- **Profile per framework** lists only frameworks with their own profile, with an *Add a framework* row and a count of
  those using the site profile.
- **Assignment grader:** the before-marking warning sits in the grade panel instead of over the page header.

## 0.31.0 (2026-12-11)
- **Check before marking** (each marker's choice, on the marking page): a learner with something still to do opens a
  short checklist first: the assessment tool details, then their RA and LLN, then **Start marking**. Marking isn't
  blocked; starting before the checks are done is logged.
- **Let the editing teachers know:** assessors who can't edit the activity can message those who can that its tool
  details are missing. The checklist shows who told them and when.
- **Warnings on the activities' marking pages** (assignment submissions and grader, quiz results and others) when tool
  details or RA and LLN are missing.
- New setting **Required tool details** (default: version, review date, reviewed by). *Tool details missing* shows
  under assessments on the marking page.
- RA and LLN pages only show learners in the assessor's groups when groups are separate.
- Details boxes stay usable without JavaScript.

## 0.30.0 (2026-12-10)
- **Yes and No columns** for RA and for LLN, nothing ticked to begin with. Only what's ticked is saved, so saving the
  page after correcting one learner no longer records everyone else as No. A learner with one answer shows *Partly
  recorded* and still counts as not recorded. Tick-all boxes on each Yes and No column.
- RA and LLN answers can be blank (not answered yet) in the database.

## 0.29.0 (2026-12-09)
- **RA and LLN gaps flagged:** on the evidence summary and evidence pack, staff see an alert listing the assessments
  still to record, and each competency is flagged *RA/LLN not recorded*, rolled up from criteria to units and
  qualifications; *Evidence complete, RA/LLN missing* when it's rated proficient or everything under it has evidence.
  Learners don't see these on their own summary or pack.
- **Marking page:** *Ready to sign off* waits for RA and LLN (*Ready once RA/LLN recorded* until then). New
  **RA/LLN** column, opening the learner's own RA and LLN page, and **Learning plan** column, linking to the learner's
  plans that cover the units. *RA/LLN to record* counts on each course and on *All my courses* (and in the Marking
  nudge block 0.2.0).
- **RA and LLN for one learner:** every assessment in the course on one page, with the same tick boxes, tick-all boxes
  and details.
- **When recorded:** the date and time each RA and LLN record was saved, and who saved it, on the RA and LLN pages and
  in the summary and evidence pack.
- **Date and time formats:** new settings *Date format* (site's language, DD/MM/YYYY, MM/DD/YYYY, YYYY-MM-DD,
  27 November 2026, 27 Nov 2026, November 27, 2026) and *Time format* (site's language, 24-hour, 12-hour), used for
  every date Evidence Reporter shows: pages, summaries, evidence packs, sample registers and its report sources.

## 0.28.0 (2026-12-08)
- **RA and LLN before release.** A new **RA and LLN** page for each assessment: for every learner, tick whether a
  reasonable adjustment was made and whether they had language, literacy and numeracy needs or support, with details
  for each "yes". Tick boxes in the column headings tick or untick a whole column. The page explains both terms and
  what to do, and that grades are held until it's done.
- **Grades held until recorded:** for grade items that count toward the final grade, the item stays hidden in the
  gradebook (hiding assignment feedback too) until every learner is recorded, then its hidden setting is put back.
  Learners who join later are held one by one. Assessments already graded when holds begin are exempt. New setting
  *Hold grades until RA and LLN are recorded* (on by default) and an hourly check.
- **Attempts share records:** activities in a Highest grade category, or a category whose activities are all linked to
  the same competencies, share one record per learner; a later attempt keeps its own only if the answers differ.
- The marking page shows RA/LLN still to record and **Grades held** under each assessment.
- LLN appears by assessment on the evidence summary and evidence pack, on each competency's evidence, and as a new
  column in validation sample registers. A recorded RA shows as "Adjustment made" when there's no detailed adjustment.
- Privacy provider covers the new records.

## 0.27.0 (2026-12-07)
- **Attempt history for databases, forums, workshops and checklists.** These activities don't have attempts of their
  own, so when an assessor marks one Not satisfactory, Evidence Reporter keeps a snapshot: the result, who marked it,
  when, and the feedback given (gradebook feedback, checklist comments, database comments, and the assessor's replies to
  the learner's forum posts). The snapshot keeps collecting feedback until the learner does more work or is marked
  again, then it's closed, so later edits and overwritten comments don't change it. Satisfactory results aren't
  snapshotted; the live result is shown as the latest attempt. Assessors don't do anything differently.
- Existing Not satisfactory marking is filled in from the gradebook's history after upgrading.
- Shown under each competency on the printable summary and in the evidence pack ("Attempt 1", "Attempt 2",
  "Attempt 3 (latest)"), and on the marking page as "Attempt n of 3" with a **No attempts left** flag when the last one
  is Not satisfactory.
- New setting **Attempts allowed** (default 3) for these activities.
- Privacy: snapshots are exported for the learner and the assessor, and deleted with the learner or the activity.

## 0.26.0 (2026-12-06)
- **Marking page** for assessors (course Reports > Marking, and All my courses): learners by assessment for a unit or
  all units, most urgent first, with each cell's status (to mark with days waiting, feedback needed, not satisfactory,
  not released, satisfactory), grade and attempt, a link to mark it, and its reasonable adjustments. Amber after 7 days,
  red after 14 (new settings). Units ready to sign off are flagged, with links to the rating page, evidence summary and
  learning plan.
- New capability `report/evidencereporter:marking`.

## 0.25.3 (2026-12-05)
- New setting **Record reasonable adjustments for**: the terminology profiles whose frameworks record reasonable
  adjustments (Australian VET and UK apprenticeships by default). An activity follows the frameworks it's linked to, so
  higher education courses get no Reasonable adjustments page, menu entry or "N/A" lines. Untick all to turn the
  feature off.

## 0.25.2 (2026-12-05)
- Learning plans changed in the same second are listed in a fixed order (oldest first), so units always appear in the
  same order.

## 0.25.1 (2026-12-05)
- Reasonable adjustments are shown per assessment: the summary and the evidence pack list every assessment linked to the
  learner's competencies, with "Reasonable adjustment: N/A" where none was made; each competency's evidence ends with
  its assessments' adjustments; sample registers show "N/A" too. "N/A" appears only where the viewer may see
  adjustments.

## 0.25.0 (2026-12-05)
- **Reasonable adjustments:** record what was adjusted for a learner in an assessment, why, and who approved it, from
  the activity's **More > Reasonable adjustments** page or the learner's evidence summary. Quiz user overrides,
  assignment user overrides and assignment extensions are offered to confirm with a reason.
- Adjustments appear on the evidence summary, in the evidence pack's summary PDF, and in a new column of validation
  sample registers.
- New capabilities `report/evidencereporter:viewadjustments` and `report/evidencereporter:manageadjustments`; settings
  for whether learners see their own, and whether reasons go into downloads (off by default). New events, and the
  privacy provider covers them.

## 0.24.0 (2026-12-04)
- Quiz question evidence now also reads mappings from **Question Bank Competency Mapping** (`qbank_comp_ext`, on the
  Moodle Marketplace), as well as Question competencies (`qbank_competencies`). Either or both can be installed; a
  question mapped in both shows once. `qbank_comp_ext` maps each version of a question separately: a mapping on any
  version counts, so editing a question doesn't lose it. It works on Moodle 4.5, where Question competencies needs 5.0.
- Assessor guides list a question's competencies from either plugin.
- Questions pass with full marks, or with Question competencies' pass setting when that plugin is installed.

## 0.23.1 (2026-12-03)
- Assessment tool details start from example text for quizzes with nothing saved yet. Each text box begins with "EXAMPLE:" (assessor instructions, conditions, resources as open book with the learner guide, reasonable adjustment), and the assessor guide's review notes list any example text left in. Admins can change the examples under Language customisation (`toolexample_*` strings).
- **Print assessor guide** button in the quiz's Assessment tool details section, and **Assessor guide** in the quiz's More menu. Both open the PDF in a new tab ready to print or save (add `download=1` to save it straight away).

## 0.23.0 (2026-12-02)
- **Quiz questions as supporting evidence** (with the new Question competencies plugin, `qbank_competencies`): questions mapped to competencies in the question bank appear under each competency, grouped by quiz attempt with the whole quiz's result (Satisfactory / Not satisfactory) and grade.
- Each question shows its number, mark and result, with links to the learner's answer to that question and, for markers, to comment on it or override the mark.
- Flags: a question passed in a quiz that wasn't satisfactory, a question not passed in a satisfactory quiz, and a quiz that isn't linked to the competency.
- Question results never rate a competency. They follow the same access and release rules as attempts, and appear in the evidence pack's summary PDF.
- **Assessor guides** for quizzes: a PDF of the blank assessment tool (tool details, units, blank learner details, instructions and conditions, reasonable adjustment, every question with its model answer, Satisfactory / Not satisfactory boxes, specific feedback and mapped competencies, mapping matrix, outcome summary, sign-off, and review notes listing what's missing). New capability `report/evidencereporter:assessorguide` (teachers, editing teachers, managers).
- **Assessment tool details** in activity settings: tool version, review date, reviewer, conditions, resources, assessor instructions and reasonable adjustment guidance.
- Evidence packs include each quiz's blank assessor guide (setting *Include blank assessor guides in evidence packs*, on by default).
- New terms for each profile: Satisfactory and Not satisfactory (Pass / Fail for higher education and UK apprenticeships, Competent / Not yet competent for South African occupational).

## 0.22.0 (2026-12-01)
- **Validation sampling** (*Reports → Validation sampling*): draw a random sample of judgements (a learner's result in a unit) from a course or category, for a unit, a framework or all, filtered by date judged, result and marks (high, middle, borderline, low or a custom range), and spread evenly across assessors, results, mark bands or courses, in total or per group.
- Each sample is recorded with its filters, the eligible population, a draw code and a population check, so it's provably random and reproducible.
- **Swaps:** swap a judgement out with a reason; it stays on the record and a replacement is drawn from the same group.
- **Evidence for a sample:** summaries or packs, one per sampled judgement covering its unit, plus a Sample register spreadsheet with columns for the validator's findings and a Sampling record. Redaction applies throughout.
- New events: validation sample drawn, judgement swapped out. The privacy provider covers samples (learners are removed; staff are anonymised).

## 0.21.0 (2026-11-30)
- **Workshop:** under each linked competency, the learner's submission (with attachments and similarity results), the grade for the submission (and any override, with feedback), each assessment received with the reviewer's grade and feedback, and the grade for the assessments they gave. Peer reviewers are shown as "Peer reviewer"; staff are named unless redacted. Learners see grades once the workshop is closed. The pack gets a Workshop record PDF and the attachments.
- **Attendance** (when the Attendance plugin is installed): every session recorded for the learner, with date, length, status, points, remarks and who took it, and a summary such as "6 sessions recorded, 83% of points (Present 5, Absent 1)". The pack gets an Attendance record PDF.
- The forum contributions block is now a general "activity records" block that any evidence source can add to, and sources for optional plugins add their own "has the learner done anything here" test only when installed.

## 0.20.0 (2026-11-29)
- **H5P activities:** each tracked attempt appears in the attempt history with its grade (or raw score, e.g. "4 / 5", when the activity isn't graded) and a link to the attempt report. The evidence pack has the score, completion, success, time spent and the result for each question.
- **SCORM packages:** each attempt the package wrote to appears with its grade, worked out the way the activity grades attempts. Staff link to the attempt report; learners, who can't open SCORM reports, link to the activity. The evidence pack has the status, score, time spent and last access for each section (SCO).
- Both count towards "Units with evidence" and are available in the Attempts custom report source.

## 0.19.0 (2026-11-28)
- **Assignment add-ons in evidence packs:** packs now include files from every enabled assignment submission and feedback plugin, not just file uploads, annotated PDFs and feedback files. Poodll audio and video recordings (and Poodll audio or video feedback) are included, as is any other add-on that stores its files in Moodle. Tested with Poodll Assignment Submission 3.1.14 and Poodll Assignment Feedback.
- For submission plugins that keep their content outside Moodle (e.g. Cloud Poodll), the attempt record includes what the plugin shows for the submission, such as a link or transcript, under "Other submission content".

## 0.18.0 (2026-11-27)
- **Forums:** for any forum linked to competencies, the summary shows the learner's contributions under each competency: the whole-forum grade first (with its rubric or marking guide), then the ratings result, then every post they wrote. Each post shows whether it started a discussion or replied, the date, its rating, attachments, similarity results (staff only) and a link to the post. Replies show the post they answered for context: staff are named, but another learner's post shows only "another learner", the subject and a short excerpt. The evidence pack gets a Forum posts PDF and the attachments in the forum's folder.
- Forums graded as a whole now show that grade, rather than the ratings grade, wherever an activity grade appears.
- Forum posts count towards "Units with evidence".

## 0.17.0 (2026-11-26)
- **Bulk downloads by course or category:** "Learners from" can now be a course (everyone with an active enrolment who can be rated on competencies) or a course category, with its subcategories by default, e.g. every learner across a qualification's unit courses.

## 0.16.0 (2026-11-25)
- **Learning plans are optional.** For a learner without a plan, the summary and evidence pack now default to **Units with evidence**: every unit the learner has evidence in (or an assessed attempt linked to), with everything below it, grouped by framework. Units they haven't started, such as electives they didn't take, are left out. It's also in the Covering menu for learners who do have plans.
- **Bulk downloads** default to learning plans, or units with evidence for learners without one, so learners without plans are no longer skipped. Only learners with neither are listed as not included.
- New terminology key `units` (plural).

## 0.15.0 (2026-11-24)
- **One unit:** "Covering" on the summary, the evidence pack and bulk downloads can now be a single unit: that competency and everything below it. Useful when an auditor samples one unit from a clustered course, where shared tasks also cover other units. Units are each competency in the learner's plans, then the top level of each framework (or, when a framework's only top-level competency is the qualification, its children).
- New terminology key `unit` (Unit / Learning outcome / KSB / Module / Competency by profile).

## 0.14.0 (2026-11-23)
- **Similarity checks:** assignment evidence shows the result from the site's similarity plugin (Turnitin, Ouriginal, Copyleaks or any plugin using Moodle's plagiarism API), for each submitted file and the online text. It uses the plugin's own badge and link, so no vendor-specific code. Staff only.
- New setting: **Show similarity results**: summary and report only (default), also in evidence packs as text, or off.
- New report column: **Similarity check**.
- Evidence sources can supply similarity results for other activity types (`get_similarity_html()`).

## 0.13.0 (2026-11-22)
- **Gradebook adjustments:** when an assessment is the only activity in its own gradebook category (e.g. alongside late or academic misconduct penalty items), and the category total differs from the assessment grade or was overridden, the summary, evidence pack and report show the final result, marked "Adjusted", with each penalty, its feedback, and the calculation in plain names. Penalties named with academic integrity words are flagged for the reviewer. Hidden penalties stay hidden from learners, and feedback follows redaction.
- New settings: **Show adjustments** (full, "Adjusted" only, or off) and **Academic integrity words**.
- New report column: **Final result (if adjusted)**.

## 0.12.0 (2026-11-21)
- **Dual-sector providers:** each competency framework can have its own terminology profile (e.g. VET for certificates, higher education for degrees), with the site profile as the default. The summary, evidence pack and bulk downloads use the profile of the frameworks they cover; a learning plan mixing frameworks with different profiles uses the site profile. In bulk downloads, each learner's pack follows its own frameworks.
- **Branding per profile:** an organisation name and sign-off statement for each profile, falling back to the site-wide ones.

## 0.11.0 (2026-11-20)
- **Settings page** (*Site administration → Plugins → Reports → Evidence Reporter*).
- **Terminology profiles**: Australian VET (default), Higher education, UK apprenticeships, South African occupational and Generic. The summary, evidence pack PDFs, README, file names and bulk index use the profile's words for learner, competency, framework, assessor, "proficient" and the document titles. Any single word can be changed through language customisation.
- **Document branding**: organisation name, logo, header and footer text on the summary, every PDF and the README; your own sign-off heading and declaration; show or hide the evidence detail, attempts and sign-off sections; a file name pattern for evidence packs.
- **Evidence sources**: everything Evidence Reporter knows about each activity type (assignment, quiz, database, forum, checklist) now sits in one module per type. Other plugins can add sources for their own activities, or replace a built-in one, through the new `collect_sources` hook. The settings page lists the sources found. Behaviour of the built-in sources is unchanged.

## 0.10.0 (2026-11-19)
- **Summaries and evidence packs per learning plan.** A new **Covering** choice on the summary page offers *Active learning plans* (all the learner's active plans together, e.g. core plus electives), any single plan (active or completed), or a competency framework.
- **Learning plans are now the default.** The summary and pack cover the learner's active plans, or their most recent plan if none is active. With no plans, they fall back to the framework, as before.
- A plan covers each of its competencies **and everything beneath them** (elements, performance criteria, evidence items), where the evidence usually sits. When several plans are covered, each gets its own heading.
- **Completed plans** show the ratings frozen when the plan was completed, with a note saying so.
- The summary, pack PDF and README name the plans covered, with their status, template and completion or due date. Pack file names use the plan name.
- **Bulk downloads** can cover each learner's learning plans (now the default) instead of a framework. Learners without a plan are listed in the index as not included.
- The report's *Print evidence summary* link opens the learner's plans, falling back to that competency's framework for learners without a plan.
- Events record which plan, plans or framework a summary or pack covered.

## 0.9.2 (2026-11-17)
- When Moodle logs completion evidence more than once for the same database or checklist activity (for example, Complete and then Complete (pass) once the grade arrives), only the latest row shows the entry's comments or the checklist's marks. Earlier rows say "Superseded by later evidence from this activity" instead of repeating them. Every rated database entry is still listed in the assessment attempts.

## 0.9.1 (2026-11-17)
- Every link in the report, the evidence summary and the attempts report now opens in a new tab: View evidence, View attempt, activity names, Print evidence summary, quiz feedback, and links that assessors put in their feedback. Each tells screen reader users it opens in a new window.

## 0.9.0 (2026-11-17)
- **Checklist activities** (the mod_checklist add-on): when a checklist is linked to a competency, the evidence link opens the learner's checklist report (their marks and comments on one page), and the feedback shows every item with its mark (assessor Yes / No, or the learner's tick for learner-marked checklists) and the comments on it, with who wrote them. Hidden items are left out.
- The evidence pack adds a **Checklist record** PDF for each linked checklist: every item, its mark, the assessor, the date and the comments. Without feedback, the comments are left out and the marks stay.
- Redaction covers checklist comments and assessor names.
- Sites without the Checklist plugin are unaffected.

## 0.8.0 (2026-11-16)
- **Username on every official document**: the printable summary, every PDF in the evidence pack (summary, attempt and entry records, prior learning details), the pack README and the bulk index now show the learner's name, username, ID number (if set) and a **learner reference** (e.g. L-3F9A12C0). The reference stays the same for a learner on this site but doesn't reveal who they are, so redacted documents can still be matched up.
- **Redaction** on the summary page, the evidence pack and bulk downloads, with three tick-boxes:
  - *Learner name*: removed from every document and file name, and from feedback, comments, notes, evidence descriptions, quiz responses, online text and prior learning details. The learner's own comments are shown as [redacted] too.
  - *Learner username*: removes the username, ID number and email address in the same places.
  - *Staff names*: assessors, markers, raters, comment authors and the person who generated the document.
  Redaction happens on the server, so the page, the pack and the download only ever hold the redacted text. The summary page's choices carry through to its pack link. File names use the learner reference when the name or username is redacted. Each redacted document says what was redacted. Files submitted by learners or uploaded by assessors are included as they are, and the README says so.
- The summary viewed, pack downloaded and bulk download created events record which redaction options were used.

## 0.7.0 (2026-11-15)
- **Database activities**: every *rated* entry is now an assessment, whatever the rating ("Not satisfactory" included), in the Assessment attempts source, the Attempt history column, the printable summary and the evidence pack. Each shows the entry's grade (its ratings combined the way the activity's aggregate type sets), Pass/Fail against the grade to pass, the rater(s), and **all the entry's comments as feedback**, oldest first, each with who wrote it and when. Links open that entry in single view. Unrated entries are left out.
- Database evidence rows in the main report link to the learner's latest **rated** entry and show its comments in the Feedback column.
- Evidence packs hold a record PDF per rated entry: the entry's content, every rating and every comment, plus files attached to the entry.

## 0.6.0 (2026-11-14)
- **Bulk evidence downloads** (Site administration → Reports → Bulk evidence downloads): evidence summaries (one PDF per learner) or full evidence packs (one ZIP per learner) for every learner on a learning plan template or in a cohort, up to 200 at a time. Built in the background as the person who asked, so their access and the release rules apply; learners they can't see are skipped and listed in index.csv. A notification links to the download when it's ready. Downloads are kept in the requester's own file area for 7 days, then deleted by a scheduled task.
- New capability report/evidencereporter:bulkdownload (Manager by default).
- Privacy provider now covers stored bulk downloads (export and delete).
- New event: Bulk evidence download created.

## 0.5.1 (2026-11-13)
- Database evidence links state the single view explicitly (mode=single) for the learner's latest entry; new test covers it.

## 0.5.0 (2026-11-13)
- **Evidence pack**: "Download evidence pack (ZIP)" on the evidence summary. One ZIP per learner and framework containing:
  - the evidence summary as a PDF;
  - every assessed assignment and quiz attempt (failed ones included), each with an attempt record PDF; for assignments, the submitted files, online text, feedback files and annotated PDFs; for quizzes, every question with the learner's answer, mark, right answer and all feedback, including marker comments;
  - evidence of prior learning details and files;
  - README.txt and manifest.csv with the size and SHA-256 checksum of every file.
  Follows the Include feedback checkbox, and the same access and release rules as the report. Downloads are logged (Evidence pack downloaded event).
- Learners with only assessment attempts in a framework (for example, failed attempts never logged as competency evidence) now get a summary and pack for it.

## 0.4.1 (2026-11-12)
- Quiz attempts: the Feedback column is now a "View answers and feedback" link to the attempt review with every question on one page (answers with specific, general and overall feedback and marker comments), in place of the quiz's generic overall feedback. Shown when the quiz's review options let the learner see feedback; staff with access to unreleased grades always see it.
- Quiz evidence links open the attempt review with all questions on one page.

## 0.4.0 (2026-11-12)
- New report source **Assessment attempts**: one row per assessed assignment attempt and finished quiz attempt, failed ones included, for each competency linked to the activity. Columns: attempt number, dates submitted and graded, grade with Pass/Fail, marker, that attempt's own feedback, release status, latest attempt, link to the attempt. Filters: outcome (Pass / Fail / No grade to pass), latest attempt only, activity type, date graded.
- New **Attempt history** column (default) on the evidence report: every attempt at the activity in one cell, with grade, marker, date and feedback.
- The printable evidence summary lists **Assessment attempts** under each competency, including competencies where the learner only has failed attempts and so no competency evidence. New Attempts count in the summary table. Include feedback applies to attempt feedback too.
- Release rules for attempts: assignment attempts follow marking workflow and gradebook hiding (earlier attempts count as released once reopened); quiz marks and overall feedback follow the quiz's own review options for learners.

## 0.3.2 (2026-11-11)
- New "Activity grade" column (default) and grade line on the evidence summary: the learner's gradebook grade for the activity, in the gradebook's display format, with the maximum and Pass/Fail when the activity has a grade to pass. Same release and superseded rules as feedback.
- Fix: the unreleased-feedback permission check is now cached per user, so scheduled reports sent to several people each get the right result.

## 0.3.1 (2026-11-11)
- "Include feedback" checkbox on the evidence summary: untick to leave assessor feedback out of the screen view and the printout. The printout then states that feedback was left out.

## 0.3.0 (2026-11-11)
- Printable competency evidence summary (print.php) for one learner and one framework: overview, every competency in framework order with current rating and judgement (gaps marked "No evidence recorded"), evidence detail with full feedback, printed URLs and a review sign-off block. Print or save as PDF from the browser.
- Same row access as the report: course teachers see only their courses' evidence (with a notice), learners see their own, release rules apply.
- Opens from the new "Print evidence summary" report column and from the learner's profile (Reports section).
- New event: Evidence summary viewed.

## 0.2.1 (2026-11-10)
- New "Current rating" column: the learner's current rating for the competency, shown on every evidence row (default column).
- "Rating" column renamed "Rating given" (the rating set by that particular evidence event).

## 0.2.0 (2026-11-10)
- Repository set up for Moodle Marketplace: GPL licence, GitHub Actions CI (Moodle 4.5, 5.1, 5.2 on PostgreSQL and MariaDB), Behat tests and a Behat/PHPUnit data generator.
- Test-data seed script moved to the separate evidencereporter-devtools repository.

## 0.1.4
- Assessor column falls back to whoever graded the activity when the evidence has no user recorded (activity-completion evidence).

## 0.1.3
- "Superseded" feedback is worked out per competency, so one activity linked to several competencies shows feedback on every row.
- Evidence links go to the learner's submission, attempt, posts or entry, even when core stored the activity page as the evidence URL.

## 0.1.2
- Seed script purge only touches its own courses and accounts.

## 0.1.1
- cli/show_sql.php prints the SQL behind any custom report, as a chosen user.

## 0.1.0
- First build: Competency evidence report source with evidence links, feedback release rules and row-level permissions.
