# AI Smart Workbook

Release: 1.1.3
Component: mod_smartworkbook

## Summary
AI Smart Workbook turns a teacher's Word or PDF workbook into an online workbook that learners fill in inside Moodle, with optional AI-suggested marks that the teacher reviews.

## Description
Teachers upload a workbook (.docx or .pdf). The plugin extracts the questions, headings, instructions, tables, images and marks, and builds an online workbook. Teachers can also add or edit questions by hand: short answer, extended response, yes/no, rating, table, heading, image or video. Optionally, model answers can be generated for every question and edited.

Learners open the activity, type their answers (saved as they go) and submit. Teachers mark each submission in the marking console. With AI marking on, each answer gets a suggested mark and comment, compared against the model answers; the teacher ticks, adjusts or overrides each one, then releases feedback. Marks go to the Moodle gradebook. Manual grading mode turns AI marking off and uses a grading checklist instead.

## Features
- Convert a Word or PDF workbook into an online workbook.
- Question editor with eight question types, document and list views.
- Optional AI model answers.
- Learner autosave, submit, and re-answer requests from the teacher.
- Student name and group member name fields.
- AI-suggested marks and comments, always reviewed by the teacher before release.
- Manual grading mode with no AI.
- Grades written to the Moodle gradebook.

## Requirements
- Moodle 4.1 to 5.3.
- An LMS Labs account (Site ID and API key from lms-labs.com), entered in LMS Labs Central Config (local_aiconfig) or the plugin settings, for the AI features. Credits: 15 per workbook conversion, 3 for model answers, 5 per student for AI marking. Building workbooks by hand, learner submissions and manual grading use no credits.
- Bring your own AI: with that licence in Central Config, Word conversion, model answers and AI marking run on the site's own AI with no credits. PDF conversion still uses LMS Labs.

## Privacy
- Stored in Moodle: learner answers, submissions, marks and teacher feedback, and names entered on the workbook. Exported and deleted through Moodle's privacy API.
- Sent to lms-labs.com (or the site's own AI provider with Bring your own AI): the uploaded workbook for conversion, and learner answers when a teacher runs AI marking.

## Installation
Install the release ZIP through Site administration > Plugins > Install plugins, then complete the upgrade. Add "AI Smart Workbook" to a course as an activity.

## Support
- Documentation: https://lms-labs.com/docs/smart-workbook
- Issues: https://github.com/lmshostingservices/moodle-mod_smartworkbook/issues

## Licence
GNU GPL v3 or later.
