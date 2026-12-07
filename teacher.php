<?php
// This file is part of Moodle - http://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.
//
// Moodle is distributed in the hope that it will be useful,
// but WITHOUT ANY WARRANTY; without even the implied warranty of
// MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
// GNU General Public License for more details.
//
// You should have received a copy of the GNU General Public License
// along with Moodle.  If not, see <http://www.gnu.org/licenses/>.

/**
 * AI Smart Workbook - Teacher dashboard.
 *
 * @package    mod_smartworkbook
 * @copyright  2026 AI Grader <support@lmshostingservices.com>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

require_once(__DIR__ . '/../../config.php');
require_once($CFG->libdir . '/completionlib.php');
require_once($CFG->libdir . '/filelib.php');
require_once(__DIR__ . '/lib.php');

$id = required_param('id', PARAM_INT);

$cm       = get_coursemodule_from_id('smartworkbook', $id, 0, false, MUST_EXIST);
$course   = $DB->get_record('course', ['id' => $cm->course], '*', MUST_EXIST);
$workbook = $DB->get_record('smartworkbook', ['id' => $cm->instance], '*', MUST_EXIST);

require_login($course, true, $cm);

$context = context_module::instance($cm->id);
require_capability('mod/smartworkbook:manage', $context);

// Bring your own AI: conversion of Word files, marking and model answers use the site's own AI (no credits).
$swownai = \mod_smartworkbook\byok::active();
$swownaibadge = '<span class="sw-ownai-badge"><i class="fa fa-key" aria-hidden="true"></i> '
    . get_string('byok_badge', 'smartworkbook') . '</span>';

// Platform manual-grading availability check
// Asks the AI Grader platform whether manual grading is permitted for this
// client/course/activity. Defaults to true (allowed) on any error or timeout.
$platformmgallowed      = true;
$platformpassingpct     = null;  // Integer 1-100 or null (no platform override).
try {
    $swapikey = get_config('local_aiconfig', 'apikey');
    if ($swapikey) {
        $swcurl = new \curl(['cache' => false]);
        $swcurl->setopt([
            'CURLOPT_TIMEOUT'        => 4,
            'CURLOPT_CONNECTTIMEOUT' => 3,
        ]);
        $swqs = http_build_query([
            'courseId'     => $cm->course,
            'cmId'         => $cm->id,
            'courseName'   => $course->fullname,
            'activityName' => $workbook->name,
        ]);
        $swcurl->setHeader(['X-Api-Key: ' . $swapikey]);
        $swresp = $swcurl->get('https://lms-labs.com/api/smartworkbook/grading-check?' . $swqs);
        if ($swresp) {
            $swdata = @json_decode($swresp, true);
            if (isset($swdata['manual_grading_allowed'])) {
                $platformmgallowed = (bool)$swdata['manual_grading_allowed'];
            }
            if (isset($swdata['passing_percentage']) && is_numeric($swdata['passing_percentage'])) {
                $platformpassingpct = (int)$swdata['passing_percentage'];
                // Apply to Moodle gradebook (grademax=100 for smartworkbook, so pct = gradepass directly).
                // gradepass lives on the grade item only — there is no smartworkbook.gradepass column.
                require_once($CFG->libdir . '/gradelib.php');
                $swgi = grade_item::fetch([
                    'courseid' => $course->id, 'itemtype' => 'mod', 'itemmodule' => 'smartworkbook',
                    'iteminstance' => $workbook->id, 'itemnumber' => 0,
                ]);
                $currentgradepass = $swgi ? (float)$swgi->gradepass : 0.0;
                if (
                    $platformpassingpct >= 0 && $platformpassingpct <= 100
                        && abs($currentgradepass - $platformpassingpct) > 0.01
                ) {
                    $swwb = clone $workbook;
                    $swwb->gradepass = (float)$platformpassingpct;
                    smartworkbook_grade_item_update($swwb);
                }
            }
        }
    }
} catch (\Throwable $swex) {
    debugging($swex->getMessage(), DEBUG_DEVELOPER);
    // Silently default to allowed on any error.
}
// If platform disallows manual grading, treat this workbook as AI-mode.
$effectivemanualgrading = (!empty($workbook->manual_grading) && $platformmgallowed);

$PAGE->set_url('/mod/smartworkbook/teacher.php', ['id' => $id]);
$PAGE->set_title(format_string($workbook->name) . ' - ' . get_string('teacherdashboard', 'smartworkbook'));
$PAGE->set_heading(format_string($course->fullname));
$PAGE->set_context($context);
$PAGE->requires->css('/mod/smartworkbook/styles.css');

$questions  = $DB->get_records('smartworkbook_question', ['workbookid' => $workbook->id], 'sortorder ASC');
$qcount    = count($questions);
$totalmarks = array_sum(array_map(function ($q) {
    return (float)$q->marks;
}, $questions));

$statuslabel = [
    'setup'     => get_string('status_setup', 'smartworkbook'),
    'ready'     => get_string('status_ready', 'smartworkbook'),
    'published' => get_string('status_published', 'smartworkbook'),
];

echo $OUTPUT->header();
echo '<div class="sw-teacher-wrap" id="sw-teacher" data-cmid="';

echo (int)$cm->id;
echo '" data-wbid="';

echo (int)$workbook->id;
echo '">' . "\n";
echo '    <!-- HEADER -->' . "\n";
echo '    <div class="sw-teacher-header">' . "\n";
echo '        <div>' . "\n";
echo '            <h2 class="sw-teacher-title">';

echo format_string($workbook->name);
echo '</h2>' . "\n";
echo '        </div>' . "\n";
echo '        <div' .
    ' ' .
        'style="display:-webkit-box;display:-ms-flexbox;display:flex;gap:10px;-webkit-box-align:center;' .
            '-ms-flex-align:center;align-items:center;-ms-flex-wrap:wrap;flex-wrap:wrap;">' . "\n";

if ($qcount > 0) {
    echo '            <button type="button" id="sw-view-student-btn" class="btn btn-outline-secondary btn-sm' .
        ' sw-preview-btn">' . "\n";
    echo '                <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor"' .
        ' stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"' .
        ' style="display:inline-block;vertical-align:-2px;margin-right:5px;">' . "\n";
    echo '                    <path d="M1 12s4-8 11-8 11 8 11 8-4 8-11 8-11-8-11-8z"/><circle cx="12" cy="12" r="3"/>' . "\n";
    echo '                </svg>' . "\n";

    echo get_string('viewasstudent', 'smartworkbook');
    echo '            </button>' . "\n";
}
echo '            <span class="sw-status-badge sw-status-';

echo s($workbook->status);
echo '" id="sw-status-badge">' . "\n";
echo '                <span class="sw-status-badge-dot"></span>' . "\n";

echo get_string('status_' . $workbook->status, 'smartworkbook');
echo '            </span>' . "\n";
echo '        </div>' . "\n";
echo '    </div>' . "\n";

if (!empty($workbook->intro)) {
    echo '    <div class="sw-intro">' . "\n";

    echo $OUTPUT->box(format_module_intro('smartworkbook', $workbook, $cm->id), 'generalbox');
    echo '    </div>' . "\n";
}
echo '    <!-- STATS STRIP -->' . "\n";
echo '    <div class="sw-stats-strip">' . "\n";
echo '        <div class="sw-stat-card">' . "\n";
echo '            <div class="sw-stat-label">Questions</div>' . "\n";
echo '            <div class="sw-stat-value sw-stat-value-accent" id="sw-stat-questions">';

echo $qcount > 0 ? $qcount : '&mdash;';
echo '</div>' . "\n";
echo '        </div>' . "\n";
echo '        <div class="sw-stat-card">' . "\n";
echo '            <div class="sw-stat-label">Total Marks</div>' . "\n";
echo '            <div class="sw-stat-value" id="sw-stat-marks">';

echo $totalmarks > 0 ? $totalmarks : '&mdash;';
echo '</div>' . "\n";
echo '        </div>' . "\n";
echo '        <div class="sw-stat-card">' . "\n";
echo '            <div class="sw-stat-label">Submissions</div>' . "\n";
echo '            <div class="sw-stat-value sw-stat-value-green" id="sw-stat-submissions">&mdash;</div>' . "\n";
echo '        </div>' . "\n";
echo '        <div class="sw-stat-card">' . "\n";
echo '            <div class="sw-stat-label">Awaiting Mark</div>' . "\n";
echo '            <div class="sw-stat-value sw-stat-value-amber" id="sw-stat-awaiting">&mdash;</div>' . "\n";
echo '        </div>' . "\n";
echo '    </div>' . "\n";
echo '    <!-- HOW TO USE CARD -->' . "\n";
echo '    <div class="sw-howto-card" id="sw-howto-card">' . "\n";
echo '        <div class="sw-howto-header" id="sw-howto-toggle" role="button" tabindex="0" aria-expanded="true">' . "\n";
echo '            <div class="sw-howto-header-left">' . "\n";
echo '                <svg class="sw-howto-icon" width="18" height="18" viewBox="0 0 24 24" fill="none"' .
    ' stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">' . "\n";
echo '                    <circle cx="12" cy="12" r="10"/><path d="M12 16v-4"/><path d="M12 8h.01"/>' . "\n";
echo '                </svg>' . "\n";
echo '                <span class="sw-howto-title">How to use AI Smart Workbook</span>' . "\n";
echo '                <span class="sw-howto-badge">Quick Start</span>' . "\n";
echo '            </div>' . "\n";
echo '            <div class="sw-howto-header-right">' . "\n";
echo '                <button type="button" class="sw-howto-dismiss-btn" id="sw-howto-dismiss">Got it, hide</button>' . "\n";
echo '                <svg class="sw-howto-chevron" id="sw-howto-chevron" width="16" height="16" viewBox="0 0' .
    ' 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round"' .
    ' stroke-linejoin="round">' . "\n";
echo '                    <polyline points="18 15 12 9 6 15"/>' . "\n";
echo '                </svg>' . "\n";
echo '            </div>' . "\n";
echo '        </div>' . "\n";
echo '        <div class="sw-howto-body" id="sw-howto-body">' . "\n";
echo '            <div class="sw-howto-steps">' . "\n";
echo '                <div class="sw-howto-step">' . "\n";
echo '                    <div class="sw-howto-step-num">1</div>' . "\n";
echo '                    <div class="sw-howto-step-content">' . "\n";
echo '                        <div class="sw-howto-step-title">Add questions &amp; content</div>' . "\n";
echo '                        <div class="sw-howto-step-desc">Click <strong>+ Add Question</strong> in the' .
    ' editor below to add questions one by one. Set the type (short answer, extended response,' .
    ' yes/no, rating, table, heading, image or video), enter the question text, and assign marks.' .
    ' Click <strong>Save Changes</strong> when done.</div>' . "\n";
echo '                    </div>' . "\n";
echo '                </div>' . "\n";
echo '                <div class="sw-howto-step">' . "\n";
echo '                    <div class="sw-howto-step-num">2</div>' . "\n";
echo '                    <div class="sw-howto-step-content">' . "\n";
echo '                        <div class="sw-howto-step-title">Generate model answers (optional)</div>' . "\n";
echo '                        <div class="sw-howto-step-desc">Click <strong>Generate Model Answers</strong> to' .
    ' have AI write polished answers for every question. ';

echo $swownai ? get_string('byok_howtoanswers', 'smartworkbook') : 'Costs <strong>3 credits</strong>.';
echo ' Review and edit them — these are what the marking engine compares student answers against.</div>' . "\n";
echo '                    </div>' . "\n";
echo '                </div>' . "\n";
echo '                <div class="sw-howto-step">' . "\n";
echo '                    <div class="sw-howto-step-num">3</div>' . "\n";
echo '                    <div class="sw-howto-step-content">' . "\n";
echo '                        <div class="sw-howto-step-title">Preview what students see</div>' . "\n";
echo '                        <div class="sw-howto-step-desc">Click <strong>View as Student</strong> (top' .
    ' right) at any time to see an exact preview of the workbook as students experience it — all' .
    ' questions, headings and layout visible in read-only mode.</div>' . "\n";
echo '                    </div>' . "\n";
echo '                </div>' . "\n";
echo '                <div class="sw-howto-step">' . "\n";
echo '                    <div class="sw-howto-step-num">4</div>' . "\n";
echo '                    <div class="sw-howto-step-content">' . "\n";
echo '                        <div class="sw-howto-step-title">Configure settings</div>' . "\n";
echo '                        <div class="sw-howto-step-desc">In the <strong>Workbook Settings</strong> card' .
    ' below, toggle the student name field on/off and choose how many group member name slots to' .
    ' show (0–6). Changes save instantly.</div>' . "\n";
echo '                    </div>' . "\n";
echo '                </div>' . "\n";
echo '                <div class="sw-howto-step">' . "\n";
echo '                    <div class="sw-howto-step-num">5</div>' . "\n";
echo '                    <div class="sw-howto-step-content">' . "\n";
echo '                        <div class="sw-howto-step-title">Publish to students</div>' . "\n";
echo '                        <div class="sw-howto-step-desc">Click <strong>Publish to Students</strong> when' .
    ' you\'re ready. The workbook goes live immediately — students see it the next time they open' .
    ' the activity. You can unpublish at any time.</div>' . "\n";
echo '                    </div>' . "\n";
echo '                </div>' . "\n";
echo '                <div class="sw-howto-step">' . "\n";
echo '                    <div class="sw-howto-step-num">6</div>' . "\n";
echo '                    <div class="sw-howto-step-content">' . "\n";
echo '                        <div class="sw-howto-step-title">Students answer &amp; submit</div>' . "\n";
echo '                        <div class="sw-howto-step-desc">Students open the activity in Moodle and type' .
    ' answers directly — everything auto-saves as they go. They click <strong>Submit' .
    ' Workbook</strong> when finished. The submission count on your stats strip updates live.</div>' . "\n";
echo '                    </div>' . "\n";
echo '                </div>' . "\n";
echo '                <div class="sw-howto-step">' . "\n";
echo '                    <div class="sw-howto-step-num">7</div>' . "\n";
echo '                    <div class="sw-howto-step-content">' . "\n";
echo '                        <div class="sw-howto-step-title">AI mark &amp; release</div>' . "\n";
echo '                        <div class="sw-howto-step-desc">Click <strong>AI Mark All Submitted</strong> (';

echo $swownai ? get_string('byok_howtomark', 'smartworkbook') : 'costs <strong>5 credits</strong> per student';
echo '). Review each AI suggestion — tick, adjust or override — then click <strong>Release Feedback</strong>.' .
    ' Marks go straight to the Moodle gradebook.</div>' . "\n";
echo '                    </div>' . "\n";
echo '                </div>' . "\n";
echo '            </div>' . "\n";
echo '            <div class="sw-howto-footer">' . "\n";
echo '                <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor"' .
    ' stroke-width="2" stroke-linecap="round" stroke-linejoin="round"' .
    ' style="display:inline-block;vertical-align:-2px;margin-right:5px;opacity:.7;">' . "\n";
echo '                    <polyline points="22 12 18 12 15 21 9 3 6 12 2 12"/>' . "\n";
echo '                </svg>' . "\n";
echo '                Stats strip (top): <strong>Questions</strong> — total questions detected &nbsp;|&nbsp;' .
    ' <strong>Total Marks</strong> — sum of all marks &nbsp;|&nbsp; <strong>Submissions</strong> —' .
    ' students who submitted &nbsp;|&nbsp; <strong>Awaiting Mark</strong> — not yet marked' . "\n";
echo '            </div>' . "\n";
echo '        </div>' . "\n";
echo '    </div>' . "\n";
echo '    <!-- UPLOAD CARD -->' . "\n";
echo '    <div class="sw-upload-card" id="sw-upload-card">' . "\n";
echo '        <div class="sw-upload-card-header">' . "\n";
echo '            <div class="sw-upload-card-title">' . "\n";
echo '                <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor"' .
    ' stroke-width="2" stroke-linecap="round" stroke-linejoin="round"' .
    ' style="display:inline-block;vertical-align:-3px;margin-right:7px;opacity:.75;">' . "\n";
echo '                    <path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"/>' . "\n";
echo '                    <polyline points="14 2 14 8 20 8"/>' . "\n";
echo '                    <line x1="12" y1="18" x2="12" y2="12"/>' . "\n";
echo '                    <line x1="9" y1="15" x2="12" y2="12"/>' . "\n";
echo '                    <line x1="15" y1="15" x2="12" y2="12"/>' . "\n";
echo '                </svg>' . "\n";
echo '                Upload &amp; Convert Workbook' . "\n";
echo '            </div>' . "\n";
echo '            <div class="sw-upload-card-meta">Upload your teacher version (.docx or .pdf) with model' .
    ' answers — AI extracts all questions, headings &amp; instructions automatically' .
    ' &nbsp;&middot;&nbsp; <strong>Max&nbsp;40&nbsp;MB</strong> &nbsp;&middot;&nbsp; ';

echo $swownai ? $swownaibadge . ' ' . get_string('byok_uploadmeta', 'smartworkbook') : '15 credits per conversion';
echo '</div>' . "\n";
echo '        </div>' . "\n";
echo '        <label class="sw-drop-zone" id="sw-drop-zone" for="sw-file-input">' . "\n";
echo '            <svg class="sw-drop-icon" width="36" height="36" viewBox="0 0 24 24" fill="none"' .
    ' stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round">' . "\n";
echo '                <polyline points="16 16 12 12 8 16"/>' . "\n";
echo '                <line x1="12" y1="12" x2="12" y2="21"/>' . "\n";
echo '                <path d="M20.39 18.39A5 5 0 0 0 18 9h-1.26A8 8 0 1 0 3 16.3"/>' . "\n";
echo '            </svg>' . "\n";
echo '            <div class="sw-drop-primary">Drop file here or <span class="sw-drop-browse">click to browse</span></div>' . "\n";
echo '            <div class="sw-drop-types">.docx &nbsp;&bull;&nbsp; .pdf</div>' . "\n";
echo '            <input type="file" id="sw-file-input" class="sw-file-input" accept=".docx,.pdf">' . "\n";
echo '        </label>' . "\n";
echo '        <div id="sw-file-chosen-wrap" class="sw-file-chosen-wrap" style="display:none;">' . "\n";
echo '            <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor"' .
    ' stroke-width="2" stroke-linecap="round" stroke-linejoin="round"' .
    ' style="flex-shrink:0;opacity:.6;">' . "\n";
echo '                <path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"/>' . "\n";
echo '                <polyline points="14 2 14 8 20 8"/>' . "\n";
echo '            </svg>' . "\n";
echo '            <span class="sw-file-chosen" id="sw-file-chosen"></span>' . "\n";
echo '            <button class="btn btn-primary" id="sw-convert-btn" style="margin-left:auto;flex-shrink:0;">' . "\n";
echo '                Convert with AI' . "\n";
echo '            </button>' . "\n";
echo '        </div>' . "\n";
echo '        <div class="sw-progress" id="sw-progress" style="display:none;">' . "\n";
echo '            <div class="sw-progress-bar-wrap">' . "\n";
echo '                <div class="sw-progress-bar" id="sw-progress-bar"></div>' . "\n";
echo '            </div>' . "\n";
echo '            <div class="sw-progress-label" id="sw-progress-label">Converting workbook &mdash; please wait...</div>' . "\n";
echo '        </div>' . "\n";
echo '    </div>' . "\n";
echo '    <!-- QUESTIONS EDITOR -->' . "\n";
echo '    <div class="sw-q-editor-wrap" id="sw-q-editor">' . "\n";
echo '        <div class="sw-q-editor-header">' . "\n";
echo '            <div>' . "\n";
echo '                <h3 class="sw-q-editor-title">Questions &amp; Content</h3>' . "\n";

if ($qcount > 0) {
    echo '                <div class="sw-q-editor-subtitle">';

    echo $qcount;
    echo ' items &mdash; ';

    echo $totalmarks;
    echo ' total marks &mdash; click any element to edit</div>' . "\n";
} else {
    echo '                <div class="sw-q-editor-subtitle">No questions yet &mdash; click <strong>+ Add' .
        ' Question</strong> to get started</div>' . "\n";
}
echo '            </div>' . "\n";
echo '            <div' .
    ' ' .
        'style="display:-webkit-box;display:-ms-flexbox;display:flex;-webkit-box-align:center;' .
            '-ms-flex-align:center;align-items:center;gap:14px;-ms-flex-wrap:wrap;flex-wrap:wrap;">' . "\n";

if ($qcount > 0) {
    echo '                <div class="sw-editor-tabs">' . "\n";
    echo '                    <button type="button" id="sw-tab-dv" class="sw-editor-tab sw-tab-active">' . "\n";
    echo '                        <svg width="13" height="13" viewBox="0 0 24 24" fill="none"' .
        ' stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"' .
        ' style="display:inline-block;vertical-align:-2px;margin-right:4px;"><rect x="3" y="3"' .
        ' width="18" height="18" rx="2"/><line x1="9" y1="3" x2="9" y2="21"/></svg>' . "\n";
    echo '                        Document View' . "\n";
    echo '                    </button>' . "\n";
    echo '                    <button type="button" id="sw-tab-ql" class="sw-editor-tab">' . "\n";
    echo '                        <svg width="13" height="13" viewBox="0 0 24 24" fill="none"' .
        ' stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"' .
        ' style="display:inline-block;vertical-align:-2px;margin-right:4px;"><line x1="8" y1="6" x2="21"' .
        ' y2="6"/><line x1="8" y1="12" x2="21" y2="12"/><line x1="8" y1="18" x2="21" y2="18"/><line' .
        ' x1="3" y1="6" x2="3.01" y2="6"/><line x1="3" y1="12" x2="3.01" y2="12"/><line x1="3" y1="18"' .
        ' x2="3.01" y2="18"/></svg>' . "\n";
    echo '                        Question List' . "\n";
    echo '                    </button>' . "\n";
    echo '                </div>' . "\n";
}
echo '                <div class="sw-q-editor-actions">' . "\n";
echo '                    <button class="btn btn-outline-secondary btn-sm" id="sw-add-question-btn">+ Add Question</button>' . "\n";

if ($qcount > 0) {
    echo '                    <button class="btn btn-outline-secondary btn-sm" id="sw-gen-answers-btn">Generate' .
        ' Model Answers</button>' . "\n";
    echo '                    <button class="btn btn-primary btn-sm" id="sw-save-questions-btn">Save Changes</button>' . "\n";
}
echo '                </div>' . "\n";
echo '            </div>' . "\n";
echo '        </div>' . "\n";
echo '        <!-- ===== DOCUMENT VIEW PANE ===== -->' . "\n";
echo '        <div id="sw-dv-wrap" class="sw-dv-wrap"';

echo $qcount === 0 ? ' style="display:none"' : '';
echo '>' . "\n";
echo '            <div class="sw-dv-paper" id="sw-dv-paper">' . "\n";

            $dvqnum = 0;
foreach ($questions as $dvq) {
    $dvisheading = ($dvq->qtype === 'heading');
    $dvisdochtml = ($dvq->qtype === 'dochtml');
    $dvisimage   = ($dvq->qtype === 'image');
    $dvisvideo   = ($dvq->qtype === 'video');
    $dvisdisplay = $dvisimage || $dvisvideo;
    if (!$dvisheading && !$dvisdisplay && !$dvisdochtml) {
        $dvqnum++;
    }

    $dvcls = 'sw-dv-item';
    if ($dvisheading) {
        $dvcls .= ' sw-dv-item-heading';
    } else if ($dvisdochtml) {
        $dvcls .= ' sw-dv-item-dochtml';
    } else if ($dvisimage) {
        $dvcls .= ' sw-dv-item-image';
    } else if ($dvisvideo) {
        $dvcls .= ' sw-dv-item-video';
    } else {
        $dvcls .= ' sw-dv-item-question';
    }
    echo '            <div class="';

    echo $dvcls;
    echo '"' . "\n";
    echo '                 data-qid="';

    echo (int)$dvq->id;
    echo '"' . "\n";
    echo '                 data-qtype="';

    echo s($dvq->qtype);
    echo '">' . "\n";

    if ($dvisdochtml) {
        echo '                <div class="sw-dv-dochtml-body">';

        echo $dvq->questiontext;
        echo '</div>' . "\n";
        echo '                <div class="sw-dv-dochtml-actions">' . "\n";
        echo '                    <button type="button" class="sw-dv-delete-btn" data-qid="';

        echo (int)$dvq->id;
        echo '">Remove</button>' . "\n";
        echo '                </div>' . "\n";
    } else if ($dvisheading) {
        echo '                <div class="sw-dv-heading-body">';

        echo format_text($dvq->questiontext, FORMAT_HTML);
        echo '</div>' . "\n";
        echo '                <div class="sw-dv-item-edit-hint">Click to edit</div>' . "\n";
    } else if ($dvisimage) {
        if (!empty($dvq->questiontext)) {
            echo '                <img src="';

            echo s($dvq->questiontext);
            echo '" class="sw-dv-image-preview" alt="">' . "\n";
        } else {
            echo '                <div class="sw-dv-image-empty">No image yet &mdash; click to upload</div>' . "\n";
        }
        echo '                <div class="sw-dv-item-edit-hint">Click to edit</div>' . "\n";
    } else if ($dvisvideo) {
        $dvvid = smartworkbook_youtube_id($dvq->questiontext ?? '');

        if ($dvvid) {
            echo '                <div class="sw-video-responsive"><iframe class="sw-youtube-embed"' . "\n";
            echo '                    src="https://www.youtube.com/embed/';

            echo s($dvvid);
            echo '"' . "\n";
            echo '                    frameborder="0" allowfullscreen></iframe></div>' . "\n";
        } else {
            echo '                <div class="sw-dv-video-empty">No video yet &mdash; click to add YouTube URL</div>' . "\n";
        }
        echo '                <div class="sw-dv-item-edit-hint">Click to edit</div>' . "\n";
    } else {
        echo '                <div class="sw-dv-q-header">' . "\n";
        echo '                    <span class="sw-dv-q-num">';

        echo !empty($dvq->label) ? s($dvq->label) : 'Q' . $dvqnum;
        echo '</span>' . "\n";
        echo '                    <span class="sw-dv-q-marks">';

        echo $dvq->marks;

        echo $dvq->marks == 1 ? 'mark' : 'marks';
        echo '</span>' . "\n";
        echo '                </div>' . "\n";
        echo '                <div class="sw-dv-q-text">';

        echo format_text($dvq->questiontext, FORMAT_HTML);
        echo '</div>' . "\n";

        if ($dvq->qtype === 'yesno') {
            echo '                <div class="sw-dv-answer-placeholder sw-dv-yesno-placeholder">' . "\n";
            echo '                    <span class="sw-dv-yesno-opt">Yes</span><span class="sw-dv-yesno-opt">No</span>' . "\n";
            echo '                </div>' . "\n";
        } else if ($dvq->qtype === 'rating') {
            echo '                <div class="sw-dv-answer-placeholder sw-dv-rating-placeholder">' . "\n";

            for ($dvr = 1; $dvr <= 5; $dvr++) {
                echo '<span class="sw-dv-rating-dot"></span>';
            }
            echo '                    <span class="sw-dv-rating-label">1 &ndash; 5</span>' . "\n";
            echo '                </div>' . "\n";
        } else if ($dvq->qtype === 'table') {
                    $dvtbl = null;
            if (!empty($dvq->model_answer)) {
                $dvtbldec = json_decode($dvq->model_answer, true);
                if (is_array($dvtbldec) && !empty($dvtbldec['sw_table'])) {
                    $dvtbl = $dvtbldec;
                }
            }
            if ($dvtbl) {
                $dvhdrbg = preg_replace('/[^#a-zA-Z0-9]/', '', $dvtbl['header_bg'] ?? '#334155');
                echo '                <div class="sw-answer-wrap sw-stable-wrap sw-dv-table-live">' . "\n";
                echo '                    <table class="sw-stable">' . "\n";

                if (!empty($dvtbl['headers'])) {
                    echo '                        <thead><tr>' . "\n";

                    foreach ($dvtbl['headers'] as $dvth) {
                        echo '                            <th class="sw-stable-th" style="background:';

                        echo $dvhdrbg;
                        echo '">';

                        echo s($dvth);
                        echo '</th>' . "\n";
                    }
                    echo '                        </tr></thead>' . "\n";
                }
                echo '                        <tbody>' . "\n";

                foreach ($dvtbl['rows'] as $dvri => $dvrow) {
                    echo '                        <tr class="';

                    echo ($dvri % 2 === 0 ? 'sw-stable-even' : 'sw-stable-odd');
                    echo '">' . "\n";

                    foreach ($dvrow as $dvcell) {
                        if (!empty($dvcell['e'])) {
                                echo '                            <td class="sw-stable-td' .
                                    ' sw-stable-td-input"><input class="sw-stable-cell" type="text" readonly' .
                                        ' placeholder="..."></td>' . "\n";
                        } else {
                                    echo '                            <td class="sw-stable-td sw-stable-td-fixed">';

                                    echo s($dvcell['v'] ?? '');
                                    echo '</td>' . "\n";
                        }
                    }
                    echo '                        </tr>' . "\n";
                }
                echo '                        </tbody>' . "\n";
                echo '                    </table>' . "\n";
                echo '                </div>' . "\n";
            } else {
                $dvtblrows = max(3, min(10, (int)$dvq->marks));
                echo '                <div class="sw-answer-wrap sw-table-answer-wrap sw-dv-table-live">' . "\n";
                echo '                    <table class="sw-table-input-grid">' . "\n";
                echo '                        <thead><tr><th>Item</th><th>Response</th></tr></thead>' . "\n";
                echo '                        <tbody>' . "\n";

                for ($dvtr = 0; $dvtr < $dvtblrows; $dvtr++) {
                    echo '                        <tr>' . "\n";
                    echo '                            <td><input class="sw-table-cell" type="text" readonly placeholder="Item ';

                    echo $dvtr + 1;
                    echo '"></td>' . "\n";
                    echo '                            <td><input class="sw-table-cell" type="text" readonly' .
                        ' placeholder="Response..."></td>' . "\n";
                    echo '                        </tr>' . "\n";
                }
                echo '                        </tbody>' . "\n";
                echo '                    </table>' . "\n";
                echo '                </div>' . "\n";
            }
        } else {
            echo '                <div class="sw-dv-answer-placeholder">' . "\n";
            echo '                    <div class="sw-dv-answer-lines">' . "\n";
            echo '                        <div class="sw-dv-answer-line"></div>' . "\n";
            echo '                        <div class="sw-dv-answer-line sw-dv-answer-line-short"></div>' . "\n";

            if ($dvq->qtype === 'long') {
                echo '<div class="sw-dv-answer-line"></div><div class="sw-dv-answer-line sw-dv-answer-line-short"></div>';
            }
            echo '                    </div>' . "\n";
            echo '                </div>' . "\n";
        }
        echo '                <div class="sw-dv-item-edit-hint">Click to edit</div>' . "\n";
    }
    echo '            </div>' . "\n";
}
echo '            </div><!-- .sw-dv-paper -->' . "\n";
echo '        </div><!-- #sw-dv-wrap -->' . "\n";
echo '        <!-- ===== QUESTION LIST PANE (existing card editor) ===== -->' . "\n";
echo '        <div id="sw-q-editor-body"';

echo $qcount === 0 ? '' : ' style="display:none"';
echo '>' . "\n";
echo '        <ul class="sw-q-list" id="sw-q-list">' . "\n";

$qnum = 0; foreach ($questions as $q) {
            $isheading  = ($q->qtype === 'heading');
            $isdisplay  = in_array($q->qtype, ['image', 'video']);
            $isdochtml  = ($q->qtype === 'dochtml');
    if (!$isheading && !$isdisplay && !$isdochtml) {
        $qnum++;
    }
    echo '            <li class="sw-q-item';

    echo ($isheading || $isdochtml) ? ' sw-q-item-heading-row' : '';

    echo $isdisplay ? ' sw-q-item-display-row' : '';
    echo '"' . "\n";
    echo '                data-qid="';

    echo (int)$q->id;
    echo '"' . "\n";
    echo '                data-qtype="';

    echo s($q->qtype);
    echo '"' . "\n";
    echo '                draggable="true">' . "\n";
    echo '                <div class="sw-q-item-header">' . "\n";
    echo '                    <span class="sw-q-drag-handle" title="Drag to reorder">&#8942;&#8942;</span>' . "\n";
    echo '                    <span class="sw-q-item-num';

    echo ($isheading || $isdochtml) ? ' sw-q-item-num-heading' : '';

    echo $isdisplay ? ' sw-q-item-num-display' : '';
    echo '">' . "\n";

    if ($isheading) {
        echo 'HDG';
    } else if ($isdochtml) {
        echo 'SEC';
    } else if ($q->qtype === 'image') {
        echo 'IMG';
    } else if ($q->qtype === 'video') {
        echo 'VID';
    } else {
        echo 'Q' . $qnum;
    }
    echo '                    </span>' . "\n";
    echo '                    <div class="sw-q-item-body">' . "\n";
    echo '                        <div class="sw-q-field-row">' . "\n";

    if (!$isdochtml) {
        echo '                            <span class="sw-q-field-label">Label</span>' . "\n";
        echo '                            <input type="text" class="sw-q-inline-input sw-q-label-input" data-qid="';

        echo (int)$q->id;
        echo '"' . "\n";
        echo '                                   value="';

        echo s($q->label);
        echo '" placeholder="e.g. Q1" style="width:72px;">' . "\n";
        echo '                            <span class="sw-q-field-label">Type</span>' . "\n";
        echo '                            <select class="sw-q-inline-select sw-q-type-select" data-qid="';

        echo (int)$q->id;
        echo '">' . "\n";
        echo '                                <option value="heading"';

        echo $q->qtype === 'heading' ? ' selected' : '';
        echo '>Section heading</option>' . "\n";
        echo '                                <option value="text"';

        echo $q->qtype === 'text' ? ' selected' : '';
        echo '>Short answer</option>' . "\n";
        echo '                                <option value="long"';

        echo $q->qtype === 'long' ? ' selected' : '';
        echo '>Extended response</option>' . "\n";
        echo '                                <option value="yesno"';

        echo $q->qtype === 'yesno' ? ' selected' : '';
        echo '>Yes / No</option>' . "\n";
        echo '                                <option value="rating"';

        echo $q->qtype === 'rating' ? ' selected' : '';
        echo '>Rating scale</option>' . "\n";
        echo '                                <option value="table"';

        echo $q->qtype === 'table' ? ' selected' : '';
        echo '>Table</option>' . "\n";
        echo '                                <option value="image"';

        echo $q->qtype === 'image' ? ' selected' : '';
        echo '>Embedded image</option>' . "\n";
        echo '                                <option value="video"';

        echo $q->qtype === 'video' ? ' selected' : '';
        echo '>YouTube video</option>' . "\n";
        echo '                            </select>' . "\n";

        if (!$isheading) {
            echo '                            <span class="sw-q-field-label">Marks</span>' . "\n";
            echo '                            <input type="number" class="sw-q-inline-input sw-q-item-marks-input" data-qid="';

            echo (int)$q->id;
            echo '"' . "\n";
            echo '                                   value="';

            echo round((float)$q->marks, 2);
            echo '" min="0.5" step="0.5" style="width:66px;">' . "\n";
        }
    } else {
        echo '                            <span style="font-size:0.82rem;color:#64748b;font-style:italic;">HTML' .
            ' display block &mdash; read-only</span>' . "\n";
    }
    echo '                            <button class="sw-q-delete-btn" data-qid="';

    echo (int)$q->id;
    echo '" title="Delete this row">&#10005;</button>' . "\n";
    echo '                        </div>' . "\n";
    echo '                        <div class="sw-q-rte-wrap">' . "\n";

    if (!$isdochtml) {
        echo '                            <div class="sw-rte-toolbar">' . "\n";
        echo '                                <button type="button" class="sw-rte-btn" data-cmd="bold"       ' .
            ' title="Bold"><strong>B</strong></button>' . "\n";
        echo '                                <button type="button" class="sw-rte-btn" data-cmd="italic"     ' .
            ' title="Italic"><em>I</em></button>' . "\n";
        echo '                                <button type="button" class="sw-rte-btn" data-cmd="underline"  ' .
            ' title="Underline"><u>U</u></button>' . "\n";
        echo '                                <span class="sw-rte-sep"></span>' . "\n";
        echo '                                <button type="button" class="sw-rte-btn" data-cmd="formatBlock"' .
            ' data-val="H2" title="Heading 2">H2</button>' . "\n";
        echo '                                <button type="button" class="sw-rte-btn" data-cmd="formatBlock"' .
            ' data-val="H3" title="Heading 3">H3</button>' . "\n";
        echo '                                <button type="button" class="sw-rte-btn" data-cmd="formatBlock"' .
            ' data-val="P"  title="Normal paragraph">P</button>' . "\n";
        echo '                                <span class="sw-rte-sep"></span>' . "\n";
        echo '                                <label class="sw-rte-color-label" title="Text colour">' . "\n";
        echo '                                    <span class="sw-rte-color-icon">A</span>' . "\n";
        echo '                                    <input type="color" class="sw-rte-color-input" value="#000000">' . "\n";
        echo '                                </label>' . "\n";
        echo '                                <span class="sw-rte-sep"></span>' . "\n";
        echo '                                <button type="button" class="sw-rte-btn" data-cmd="removeFormat"' .
            ' title="Clear formatting">&#10005; fmt</button>' . "\n";
        echo '                            </div>' . "\n";
        echo '                            <div class="sw-q-text-area sw-q-text-input sw-q-rte-editor"' . "\n";
        echo '                                 contenteditable="true"' . "\n";
        echo '                                 data-qid="';

        echo (int)$q->id;
        echo '"' . "\n";
        echo '                                 data-placeholder="';

        echo $isheading ? 'Section heading text...' : 'Question text...';
        echo '"' . "\n";

        echo $isdisplay ? 'style="display:none"' : '';
        echo '                            >';

        echo ($isdisplay ? '' : $q->questiontext);
        echo '</div>' . "\n";
    } else {
        echo '                            <div class="sw-dochtml-preview"' .
            ' style="pointer-events:none;margin-top:6px;overflow-x:auto;">' . "\n";

        echo $q->questiontext;
        echo '                            </div>' . "\n";
    }
    echo '                        </div>' . "\n";
    echo '                        <!-- IMAGE ZONE: paste / upload an image (shown for image qtype) -->' . "\n";
    echo '                        <div class="sw-img-zone" data-qid="';

    echo (int)$q->id;
    echo '"' . "\n";
    echo '                             style="';

    echo $q->qtype === 'image' ? '' : 'display:none';
    echo '">' . "\n";

    if ($q->qtype === 'image' && !empty($q->questiontext)) {
        echo '                            <img class="sw-img-preview" src="';

        echo s($q->questiontext);
        echo '" alt="Embedded image">' . "\n";
    } else {
        echo '                            <img class="sw-img-preview" src="" alt="" style="display:none">' . "\n";
    }
    echo '                            <div class="sw-img-paste-area" tabindex="0">' . "\n";
    echo '                                <span class="sw-paste-msg">Click here, then press <kbd>Ctrl+V</kbd>' .
        ' to paste an image &mdash; or drag &amp; drop a file</span>' . "\n";
    echo '                            </div>' . "\n";
    echo '                            <label class="sw-img-upload-label">' . "\n";
    echo '                                Upload image file' . "\n";
    echo '                                <input type="file" class="sw-img-file-input"' .
        ' accept="image/png,image/jpeg,image/gif,image/webp">' . "\n";
    echo '                            </label>' . "\n";
    echo '                            <span class="sw-img-status"></span>' . "\n";
    echo '                            <!-- Preserves the data URI across save_questions calls -->' . "\n";
    echo '                            <input type="hidden" class="sw-img-data-input"' . "\n";
    echo '                                   value="';

    echo ($q->qtype === 'image') ? s($q->questiontext) : '';
    echo '">' . "\n";
    echo '                        </div>' . "\n";
    echo '                        <!-- VIDEO ZONE: enter a YouTube URL (shown for video qtype) -->' . "\n";
    echo '                        <div class="sw-video-zone" data-qid="';

    echo (int)$q->id;
    echo '"' . "\n";
    echo '                             style="';

    echo $q->qtype === 'video' ? '' : 'display:none';
    echo '">' . "\n";
    echo '                            <input type="url" class="sw-video-url-input"' . "\n";
    echo '                                   placeholder="Paste YouTube URL here (e.g.' .
        ' https://www.youtube.com/watch?v=...)"' . "\n";
    echo '                                   data-qid="';

    echo (int)$q->id;
    echo '"' . "\n";
    echo '                                   value="';

    echo ($q->qtype === 'video') ? s($q->questiontext) : '';
    echo '">' . "\n";
    echo '                            <div class="sw-video-preview">' . "\n";

    if ($q->qtype === 'video' && !empty($q->questiontext)) {
                                    $pvvid = smartworkbook_youtube_id($q->questiontext);
        if ($pvvid) {
            echo '                                <div class="sw-video-responsive">' . "\n";
            echo '                                    <iframe src="https://www.youtube.com/embed/';

            echo s($pvvid);
            echo '"' . "\n";
            echo '                                            frameborder="0" allowfullscreen' .
                ' class="sw-youtube-embed"></iframe>' . "\n";
            echo '                                </div>' . "\n";
        }
    }
    echo '                            </div>' . "\n";
    echo '                        </div>' . "\n";
    echo '                    </div>' . "\n";
    echo '                </div>' . "\n";

    if (!$isheading && !$isdisplay && !$isdochtml) {
        echo '                <div class="sw-q-sub-grid" style="padding-left:52px;">' . "\n";
        echo '                    <div class="sw-q-sub-grid-col">' . "\n";
        echo '                        <!-- Plain model answer (non-table types) -->' . "\n";
        echo '                        <label class="sw-q-sub-label sw-model-plain-lbl"';

        echo $q->qtype === 'table' ? ' style="display:none"' : '';
        echo '>Model answer</label>' . "\n";
        echo '                        <!-- Table builder label (table type only) -->' . "\n";
        echo '                        <label class="sw-q-sub-label sw-model-table-lbl"';

        echo $q->qtype !== 'table' ? ' style="display:none"' : '';
        echo '>Table Builder</label>' . "\n";
        echo '                        <!-- Single model_answer textarea — stores JSON for table type, plain' .
            ' text otherwise -->' . "\n";
        echo '                        <textarea class="sw-q-text-area sw-q-model-input" data-qid="';

        echo (int)$q->id;
        echo '" rows="2"' . "\n";
        echo '                                  placeholder="Model answer for AI marking..."' . "\n";

        echo $q->qtype === 'table' ? 'style="display:none"' : '';
        echo '>';

        echo s($q->model_answer ?? '');
        echo '</textarea>' . "\n";
        echo '                        <!-- Table builder UI (shown for table type) -->' . "\n";
        echo '                        <div class="sw-te-wrap" data-qid="';

        echo (int)$q->id;
        echo '"';

        echo $q->qtype !== 'table' ? ' style="display:none"' : '';
        echo '></div>' . "\n";
        echo '                        <div class="sw-te-controls"';

        echo $q->qtype !== 'table' ? ' style="display:none"' : '';
        echo '>' . "\n";
        echo '                            <button type="button" class="sw-te-ctrl-btn" data-action="add-row">+ Row</button>' . "\n";
        echo '                            <button type="button" class="sw-te-ctrl-btn" data-action="del-row">- Row</button>' . "\n";
        echo '                            <button type="button" class="sw-te-ctrl-btn" data-action="add-col">+' .
            ' Column</button>' . "\n";
        echo '                            <button type="button" class="sw-te-ctrl-btn" data-action="del-col">-' .
            ' Column</button>' . "\n";
        echo '                            <label class="sw-te-color-lbl">Header colour&nbsp;<input type="color"' .
            ' class="sw-te-hdr-color" value="#334155"></label>' . "\n";
        echo '                        </div>' . "\n";
        echo '                        <p class="sw-te-hint"';

        echo $q->qtype !== 'table' ? ' style="display:none"' : '';
        echo '>&#128274; = pre-filled &nbsp;&bull;&nbsp; &#9999; = student fills. Click icon to toggle.</p>' . "\n";
        echo '                    </div>' . "\n";
        echo '                    <div class="sw-q-sub-grid-col">' . "\n";
        echo '                        <label class="sw-q-sub-label">Rubric / marking notes</label>' . "\n";
        echo '                        <textarea class="sw-q-text-area sw-q-rubric-input" data-qid="';

        echo (int)$q->id;
        echo '" rows="2"' . "\n";
        echo '                                  placeholder="Marking guidance for AI and teacher...">';

        echo s($q->rubric_notes ?? '');
        echo '</textarea>' . "\n";
        echo '                    </div>' . "\n";
        echo '                </div>' . "\n";
    }
    echo '            </li>' . "\n";
}

if ($qcount === 0) {
    echo '        <li class="sw-q-empty-state" style="list-style:none;padding:40px 24px;text-align:center;color:#94a3b8;">' . "\n";
    echo '            <div style="font-size:2rem;margin-bottom:12px;opacity:0.4;">' . "\n";
    echo '                <svg width="40" height="40" viewBox="0 0 24 24" fill="none" stroke="currentColor"' .
        ' stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round"' .
        ' style="display:inline-block;vertical-align:middle;"><line x1="12" y1="5" x2="12"' .
        ' y2="19"/><line x1="5" y1="12" x2="19" y2="12"/></svg>' . "\n";
    echo '            </div>' . "\n";
    echo '            <div style="font-size:0.95rem;font-weight:600;color:#64748b;margin-bottom:6px;">No' .
        ' questions yet</div>' . "\n";
    echo '            <div style="font-size:0.84rem;color:#94a3b8;">Click <strong>+ Add Question</strong> above' .
        ' to add your first question.</div>' . "\n";
    echo '        </li>' . "\n";
}
echo '        </ul>' . "\n";
echo '        </div><!-- #sw-q-editor-body -->' . "\n";
echo '    </div><!-- .sw-q-editor-wrap -->' . "\n";
echo '    <!-- FLOATING EDIT PANEL -->' . "\n";
echo '    <div id="sw-fp" class="sw-fp" style="display:none;" role="dialog" aria-modal="true">' . "\n";
echo '        <div class="sw-fp-header">' . "\n";
echo '            <span class="sw-fp-badge sw-fp-badge-question" id="sw-fp-badge">Q</span>' . "\n";
echo '            <span class="sw-fp-title" id="sw-fp-title">Edit</span>' . "\n";
echo '            <button type="button" class="sw-fp-close" id="sw-fp-close" aria-label="Close">&times;</button>' . "\n";
echo '        </div>' . "\n";
echo '        <div class="sw-fp-body" id="sw-fp-body"></div>' . "\n";
echo '        <div class="sw-fp-footer">' . "\n";
echo '            <button type="button" class="btn btn-sm btn-outline-danger" id="sw-fp-delete">Delete</button>' . "\n";
echo '            <div style="margin-left:auto;display:-webkit-box;display:-ms-flexbox;display:flex;gap:8px;">' . "\n";
echo '                <button type="button" class="btn btn-sm btn-outline-secondary" id="sw-fp-cancel">Cancel</button>' . "\n";
echo '                <button type="button" class="btn btn-sm btn-primary" id="sw-fp-save">Save</button>' . "\n";
echo '            </div>' . "\n";
echo '        </div>' . "\n";
echo '    </div>' . "\n";
echo '    <div id="sw-fp-backdrop" class="sw-fp-backdrop" style="display:none;" aria-hidden="true"></div>' . "\n";
echo '    <!-- WORKBOOK SETTINGS -->' . "\n";

if ($qcount > 0) {
    echo '    <div class="sw-publish-card sw-settings-card" id="sw-settings-card">' . "\n";
    echo '        <div class="sw-publish-card-info">' . "\n";
    echo '            <div class="sw-publish-card-title">Workbook Settings</div>' . "\n";
    echo '            <div class="sw-publish-card-sub">Configure header fields, group work options, and how' .
        ' submissions are graded.</div>' . "\n";
    echo '        </div>' . "\n";
    echo '        <div class="sw-settings-fields">' . "\n";
    echo '            <label class="sw-settings-toggle-label">' . "\n";
    echo '                <input type="checkbox" id="sw-setting-studentname" class="sw-settings-checkbox"' . "\n";

    echo !empty($workbook->showstudentname) ? 'checked' : '';
    echo '>' . "\n";
    echo '                <span>Show student name field</span>' . "\n";
    echo '            </label>' . "\n";
    echo '            <div class="sw-settings-row">' . "\n";
    echo '                <label class="sw-settings-label" for="sw-setting-groupmembers">Group member slots</label>' . "\n";
    echo '                <select id="sw-setting-groupmembers" class="sw-settings-select">' . "\n";
    echo '                    <option value="0" ';

    echo ((int)($workbook->numgroupmembers ?? 0) === 0) ? 'selected' : '';
    echo '>None (hidden)</option>' . "\n";

    for ($si = 1; $si <= 6; $si++) {
        echo '                    <option value="';

        echo $si;
        echo '" ';

        echo ((int)($workbook->numgroupmembers ?? 0) === $si) ? 'selected' : '';
        echo '>' . "\n";

        echo $si;
        echo ' member';

        echo $si > 1 ? 's' : '';
        echo '                    </option>' . "\n";
    }
    echo '                </select>' . "\n";
    echo '            </div>' . "\n";
    echo '            <div class="sw-settings-divider"></div>' . "\n";

    if ($platformmgallowed) {
        echo '            <label class="sw-settings-toggle-label sw-settings-toggle-grading">' . "\n";
        echo '                <input type="checkbox" id="sw-setting-manualgrading" class="sw-settings-checkbox"' . "\n";

        echo !empty($workbook->manual_grading) ? 'checked' : '';
        echo '>' . "\n";
        echo '                <span>' . "\n";
        echo '                    <strong>Manual grading mode</strong>' . "\n";
        echo '                    <span class="sw-settings-sub-hint">Disable AI marking — use the grading' .
            ' checklist instead. No AI credits used.</span>' . "\n";
        echo '                </span>' . "\n";
        echo '            </label>' . "\n";
    } else {
        echo '            <div class="sw-mg-disabled-notice">' . "\n";
        echo '                <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor"' .
            ' stroke-width="2" stroke-linecap="round" stroke-linejoin="round"' .
            ' style="display:inline-block;vertical-align:-2px;margin-right:5px;opacity:.6;"><circle cx="12"' .
            ' cy="12" r="10"/><line x1="12" y1="8" x2="12" y2="12"/><line x1="12" y1="16" x2="12.01"' .
            ' y2="16"/></svg>' . "\n";
        echo '                Manual grading is disabled by your platform administrator for this activity.' . "\n";
        echo '            </div>' . "\n";
    }
    echo '            <span class="sw-settings-saved" id="sw-settings-saved" style="display:none;">&#10003; Saved</span>' . "\n";
    echo '        </div>' . "\n";
    echo '    </div>' . "\n";
}
echo '    <!-- PUBLISH / UNPUBLISH -->' . "\n";

if ($qcount > 0) {
    if ($workbook->status !== 'published') {
        echo '    <div class="sw-publish-card" id="sw-publish-section">' . "\n";
        echo '        <div class="sw-publish-card-info">' . "\n";
        echo '            <div class="sw-publish-card-title">Ready to publish?</div>' . "\n";
        echo '            <div class="sw-publish-card-sub">Save your questions first, then publish to make this' .
            ' workbook available to students.</div>' . "\n";
        echo '        </div>' . "\n";
        echo '        <div' .
            ' ' .
                'style="display:-webkit-box;display:-ms-flexbox;display:flex;gap:10px;-webkit-box-align:center;' .
                    '-ms-flex-align:center;align-items:center;-ms-flex-wrap:wrap;flex-wrap:wrap;">' . "\n";
        echo '            <span class="sw-publish-note" id="sw-publish-note"></span>' . "\n";
        echo '            <button class="btn btn-success" id="sw-publish-btn">Publish to Students</button>' . "\n";
        echo '        </div>' . "\n";
        echo '    </div>' . "\n";
    } else {
        echo '    <div class="sw-publish-card sw-unpublish-card" id="sw-publish-section">' . "\n";
        echo '        <div class="sw-publish-card-info">' . "\n";
        echo '            <div class="sw-publish-card-title">Workbook is published</div>' . "\n";
        echo '            <div class="sw-publish-card-sub">Students can currently access and submit this' .
            ' workbook. Unpublish to take it offline.</div>' . "\n";
        echo '        </div>' . "\n";
        echo '        <div' .
            ' ' .
                'style="display:-webkit-box;display:-ms-flexbox;display:flex;gap:10px;-webkit-box-align:center;' .
                    '-ms-flex-align:center;align-items:center;-ms-flex-wrap:wrap;flex-wrap:wrap;">' . "\n";
        echo '            <span class="sw-publish-note" id="sw-publish-note"></span>' . "\n";
        echo '            <button class="btn btn-warning" id="sw-unpublish-btn">Unpublish</button>' . "\n";
        echo '        </div>' . "\n";
        echo '    </div>' . "\n";
    }
}
echo '    <!-- SUBMISSIONS -->' . "\n";
echo '    <div class="sw-submissions-wrap" id="sw-submissions-wrap">' . "\n";
echo '        <div class="sw-sub-header">' . "\n";
echo '            <div>' . "\n";
echo '                <h3 class="sw-sub-title">Student Submissions</h3>' . "\n";
echo '                <div class="sw-sub-count" id="sw-sub-count">Loading...</div>' . "\n";
echo '            </div>' . "\n";

if (!$effectivemanualgrading) {
    echo '            <button class="btn btn-primary btn-sm sw-ai-mark-all-btn" id="sw-ai-mark-all-btn">' . "\n";
    echo '                AI Mark All Submitted' . "\n";
    echo '                <small style="display:block;font-size:0.72rem;font-weight:400;opacity:0.85;">';

    echo $swownai ? s(get_string('byok_eachownai', 'smartworkbook')) : '(5 credits each)';
    echo '</small>' . "\n";
    echo '            </button>' . "\n";
} else {
    echo '            <span class="sw-manual-mode-badge">' . "\n";
    echo '                <svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor"' .
        ' stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"' .
        ' style="display:inline-block;vertical-align:-2px;margin-right:4px;"><path d="M11 4H4a2 2 0 0' .
        ' 0-2 2v14a2 2 0 0 0 2 2h14a2 2 0 0 0 2-2v-7"/><path d="M18.5 2.5a2.121 2.121 0 0 1 3 3L12 15l-4' .
        ' 1 1-4 9.5-9.5z"/></svg>' . "\n";
    echo '                Manual Grading Mode' . "\n";
    echo '            </span>' . "\n";
}
echo '        </div>' . "\n";
echo '        <div id="sw-submissions-body">' . "\n";
echo '            <table class="sw-sub-table">' . "\n";
echo '                <thead>' . "\n";
echo '                    <tr>' . "\n";
echo '                        <th>Student</th>' . "\n";
echo '                        <th>Status</th>' . "\n";
echo '                        <th>Score</th>' . "\n";
echo '                        <th>Submitted</th>' . "\n";
echo '                        <th>Actions</th>' . "\n";
echo '                    </tr>' . "\n";
echo '                </thead>' . "\n";
echo '                <tbody id="sw-sub-tbody">' . "\n";
echo '                    <tr><td colspan="5" style="padding:32px;text-align:center;color:#94a3b8;">Loading...</td></tr>' . "\n";
echo '                </tbody>' . "\n";
echo '            </table>' . "\n";
echo '        </div>' . "\n";
echo '    </div>' . "\n";
echo '    <!-- STUDENT PREVIEW OVERLAY -->' . "\n";

if ($qcount > 0) {
        // Calculate total marks (excluding headings, dochtml, image, video).
        $pvtotalqmarks = 0.0;
    foreach ($questions as $pvqtmp) {
        if (!in_array($pvqtmp->qtype, ['heading', 'dochtml', 'image', 'video'])) {
            $pvtotalqmarks += (float)$pvqtmp->marks;
        }
    }
        $pvqarray  = array_values((array)$questions);
        $pvqcount  = count($pvqarray);
    echo '    <div class="sw-student-preview-overlay" id="sw-student-preview-overlay">' . "\n";
    echo '        <div class="sw-student-preview-inner">' . "\n";
    echo '            <!-- Banner -->' . "\n";
    echo '            <div class="sw-preview-banner" style="margin-bottom:24px;">' . "\n";
    echo '                <div class="sw-preview-banner-icon">' . "\n";
    echo '                    <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor"' .
        ' stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round">' . "\n";
    echo '                        <path d="M1 12s4-8 11-8 11 8 11 8-4 8-11 8-11-8-11-8z"/><circle cx="12" cy="12" r="3"/>' . "\n";
    echo '                    </svg>' . "\n";
    echo '                </div>' . "\n";
    echo '                <div class="sw-preview-banner-body">' . "\n";
    echo '                    <strong>Teacher Preview</strong> &mdash; This is how your workbook appears to students.' . "\n";
    echo '                    Autosave and submission are disabled in preview mode.' . "\n";
    echo '                    To see the real experience, <strong>log in to Moodle as a real student</strong>.' . "\n";
    echo '                </div>' . "\n";
    echo '                <button type="button" id="sw-student-preview-close" class="sw-preview-banner-back btn btn-sm">' . "\n";
    echo '                    &times; Close Preview' . "\n";
    echo '                </button>' . "\n";
    echo '            </div>' . "\n";
    echo '            <!-- Workbook content rendered in student style -->' . "\n";
    echo '            <div class="sw-workbook-wrap">' . "\n";
    echo '                <h2 class="sw-workbook-title">';

    echo format_string($workbook->name);
    echo '</h2>' . "\n";
    echo '                <!-- Student name (preview, visibility controlled by settings toggle) -->' . "\n";
    echo '                <div class="sw-meta-block" id="sw-pv-studentname-block"' . "\n";
    echo '                     style="';

    echo empty($workbook->showstudentname) ? 'display:none;' : '';
    echo '">' . "\n";
    echo '                    <span class="sw-meta-label">';

    echo get_string('studentname_label', 'smartworkbook');
    echo ':</span>' . "\n";
    echo '                    <input class="sw-student-name-input" type="text" readonly' . "\n";
    echo '                           value="';

    echo s(fullname($USER));
    echo '"' . "\n";
    echo '                          ' .
        ' style="color:#94a3b8;background:transparent;border:none;cursor:default;font-style:italic;">' . "\n";
    echo '                </div>' . "\n";
    echo '                <!-- Group members (preview) -->' . "\n";
    echo '                <div class="sw-meta-block sw-group-members-block" id="sw-pv-groupmembers-block"' . "\n";
    echo '                     style="';

    echo ((int)($workbook->numgroupmembers ?? 0) === 0) ? 'display:none;' : '';
    echo '">' . "\n";
    echo '                    <div class="sw-meta-heading">';

    echo get_string('groupmembers_label', 'smartworkbook');
    echo '</div>' . "\n";

    for ($pvgm = 1; $pvgm <= 6; $pvgm++) {
        echo '                    <div class="sw-meta-row" id="sw-pv-gm-row-';

        echo $pvgm;
        echo '"' . "\n";
        echo '                         style="';

        echo ($pvgm > (int)($workbook->numgroupmembers ?? 0)) ? 'display:none;' : '';
        echo '">' . "\n";
        echo '                        <span class="sw-meta-label">';

        echo get_string('groupmember_n', 'smartworkbook', $pvgm);
        echo ':</span>' . "\n";
        echo '                        <input class="sw-group-member-input" type="text" readonly' .
            ' placeholder="Enter name...">' . "\n";
        echo '                    </div>' . "\n";
    }
    echo '                </div>' . "\n";

    if ($pvtotalqmarks > 0) {
        echo '                <div class="sw-marks-banner">' . "\n";
        echo '                    <div class="sw-marks-banner-inner">' . "\n";
        echo '                        <div class="sw-marks-banner-item">' . "\n";
        echo '                            <span class="sw-marks-banner-label">Total marks</span>' . "\n";
        echo '                            <span class="sw-marks-banner-value">';

        echo $pvtotalqmarks;
        echo '</span>' . "\n";
        echo '                        </div>' . "\n";
        echo '                    </div>' . "\n";
        echo '                </div>' . "\n";
    }

                $pvqi      = 0;
                $pvqindex = 0;
    while ($pvqi < $pvqcount) {
        $pvq = $pvqarray[$pvqi];

        // Rich HTML block (dochtml).
        if ($pvq->qtype === 'dochtml') {
            echo '<div class="sw-doc-html-block">' . $pvq->questiontext . '</div>';
            $pvqi++;
            continue;
        }

        // Embedded image block (display-only).
        if ($pvq->qtype === 'image') {
            if (!empty($pvq->questiontext)) {
                echo '<div class="sw-image-block"><img src="' . s($pvq->questiontext) . '" class="sw-embedded-img" alt=""></div>';
            }
            $pvqi++;
            continue;
        }

        // YouTube video block (display-only).
        if ($pvq->qtype === 'video') {
            if (!empty($pvq->questiontext)) {
                $pvyvid = smartworkbook_youtube_id($pvq->questiontext);
                if ($pvyvid) {
                    echo '<div class="sw-video-block"><div class="sw-video-responsive">'
                        . '<iframe class="sw-youtube-embed" src="https://www.youtube.com/embed/' . s($pvyvid) .
                            '" frameborder="0" allowfullscreen></iframe>'
                        . '</div></div>';
                }
            }
            $pvqi++;
            continue;
        }

        // Consecutive heading group.
        if ($pvq->qtype === 'heading') {
            // Peek ahead: suppress orphaned trailing heading groups that
            // have no answerable questions following them.
            $pvpeek = $pvqi;
            while ($pvpeek < $pvqcount && $pvqarray[$pvpeek]->qtype === 'heading') {
                $pvpeek++;
            }
            $pvhasfollowing = false;
            for ($pvpk = $pvpeek; $pvpk < $pvqcount; $pvpk++) {
                if (!in_array($pvqarray[$pvpk]->qtype, ['heading', 'dochtml', 'image', 'video'])) {
                    $pvhasfollowing = true;
                    break;
                }
            }

            $pvblock = [];
            while ($pvqi < $pvqcount && $pvqarray[$pvqi]->qtype === 'heading') {
                $pvblock[] = format_text($pvqarray[$pvqi]->questiontext, FORMAT_HTML);
                $pvqi++;
            }

            if ($pvhasfollowing) {
                $pvfirstplain = strip_tags($pvblock[0] ?? '');
                echo '<div class="sw-section-block">';
                echo smartworkbook_section_badge_html($pvfirstplain, $pvblock[0] ?? '');
                if (count($pvblock) > 1) {
                    echo '<div class="sw-section-body">';
                    for ($pvbi = 1; $pvbi < count($pvblock); $pvbi++) {
                        echo '<p class="sw-section-para">' . $pvblock[$pvbi] . '</p>';
                    }
                    echo '</div>';
                }
                echo '</div>';
            }
            continue;
        }

        // Answerable question.
        $pvqindex++;
        echo '<div class="sw-question" data-qtype="' . s($pvq->qtype) . '">';

        // Header.
        echo '<div class="sw-question-header">';
        $pvlabel = !empty($pvq->label)
            ? '<span class="sw-q-label">' . s($pvq->label) . '</span> '
            : '<span class="sw-q-label">Q' . $pvqindex . '</span> ';
        echo $pvlabel;
        echo '<span class="sw-q-marks sw-q-marks-avail">' . $pvq->marks . ' mark' . ($pvq->marks != 1 ? 's' : '') . '</span>';
        echo '</div>';

        // Body.
        echo '<div class="sw-question-body">' . format_text($pvq->questiontext, FORMAT_HTML) . '</div>';

        // Answer area (all read-only / disabled).
        if ($pvq->qtype === 'yesno') {
            echo '<div class="sw-answer sw-yesno" data-readonly="1">';
            echo '<label><input type="radio" name="pv_yesno_' . $pvq->id . '" value="Yes" disabled> Yes</label>';
            echo '<label><input type="radio" name="pv_yesno_' . $pvq->id . '" value="No" disabled> No</label>';
            echo '</div>';
        } else if ($pvq->qtype === 'rating') {
            echo '<div class="sw-answer sw-rating" data-readonly="1">';
            for ($pvr = 1; $pvr <= 5; $pvr++) {
                echo '<label class="sw-rating-label"><input type="radio" name="pv_rating_' . $pvq->id . '" value="' . $pvr
                    . '" disabled> ' . $pvr . '</label>';
            }
            echo '</div>';
        } else if ($pvq->qtype === 'table') {
            // Check for structured table definition.
            $pvtbl = null;
            if (!empty($pvq->model_answer)) {
                $pvtbldec = json_decode($pvq->model_answer, true);
                if (is_array($pvtbldec) && !empty($pvtbldec['sw_table'])) {
                    $pvtbl = $pvtbldec;
                }
            }
            if ($pvtbl) {
                $pvhdrbg = preg_replace('/[^#a-zA-Z0-9]/', '', $pvtbl['header_bg'] ?? '#334155');
                echo '<div class="sw-answer-wrap sw-stable-wrap">';
                echo '<table class="sw-stable">';
                if (!empty($pvtbl['headers'])) {
                    echo '<thead><tr>';
                    foreach ($pvtbl['headers'] as $pvth) {
                        echo '<th class="sw-stable-th" style="background:' . $pvhdrbg . '">' . s($pvth) . '</th>';
                    }
                    echo '</tr></thead>';
                }
                echo '<tbody>';
                foreach ($pvtbl['rows'] as $pvri => $pvrow) {
                    echo '<tr class="' . ($pvri % 2 === 0 ? 'sw-stable-even' : 'sw-stable-odd') . '">';
                    foreach ($pvrow as $pvcell) {
                        if (!empty($pvcell['e'])) {
                            echo '<td class="sw-stable-td sw-stable-td-input"><input class="sw-stable-cell"' .
                                ' type="text" readonly placeholder="..."></td>';
                        } else {
                            echo '<td class="sw-stable-td sw-stable-td-fixed">' . s($pvcell['v'] ?? '') . '</td>';
                        }
                    }
                    echo '</tr>';
                }
                echo '</tbody></table></div>';
            } else {
                $pvnumrows = max(3, min(10, (int)$pvq->marks));
                echo '<div class="sw-answer-wrap sw-table-answer-wrap">';
                echo '<table class="sw-table-input-grid">';
                echo '<thead><tr><th>Item</th><th>Response</th></tr></thead><tbody>';
                for ($pvrow2 = 0; $pvrow2 < $pvnumrows; $pvrow2++) {
                    echo '<tr>';
                    echo '<td><input class="sw-table-cell" type="text" value="" readonly placeholder="Item ' . ($pvrow2 + 1)
                        . '"></td>';
                    echo '<td><input class="sw-table-cell" type="text" value="" readonly placeholder="Response..."></td>';
                    echo '</tr>';
                }
                echo '</tbody></table>';
                echo '</div>';
            }
        } else {
            $pvrows = ($pvq->qtype === 'long') ? 6 : 3;
            echo '<div class="sw-answer-wrap">';
            echo '<textarea class="sw-answer-text" rows="' . $pvrows .
                '" readonly placeholder="Type your answer here..."></textarea>';
            echo '</div>';
        }

        echo '</div>'; // End .sw-question.
        $pvqi++;
    }
    echo '            </div><!-- .sw-workbook-wrap -->' . "\n";
    echo '        </div><!-- .sw-student-preview-inner -->' . "\n";
    echo '    </div><!-- .sw-student-preview-overlay -->' . "\n";
}
echo '    <!-- MANUAL GRADING CONSOLE OVERLAY -->' . "\n";
echo '    <div class="sw-console-overlay" id="sw-manual-overlay" style="display:none;">' . "\n";
echo '        <div class="sw-console-panel sw-manual-panel" id="sw-manual-panel">' . "\n";
echo '            <button class="sw-console-close" id="sw-manual-close" type="button">&times;</button>' . "\n";
echo '            <div class="sw-console-header">' . "\n";
echo '                <div class="sw-manual-header-top">' . "\n";
echo '                    <h3 class="sw-console-title">Grading Checklist</h3>' . "\n";
echo '                    <span class="sw-manual-mode-label">' . "\n";
echo '                        <svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor"' .
    ' stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"' .
    ' style="display:inline-block;vertical-align:-1px;margin-right:3px;"><polyline points="9 11 12' .
    ' 14 22 4"/><path d="M21 12v7a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h11"/></svg>' . "\n";
echo '                        Manual Grading' . "\n";
echo '                    </span>' . "\n";
echo '                </div>' . "\n";
echo '                <p class="sw-console-student" id="sw-manual-student-name"></p>' . "\n";
echo '            </div>' . "\n";
echo '            <div class="sw-console-totals" id="sw-manual-totals">' . "\n";
echo '                <div>' . "\n";
echo '                    <div class="sw-console-totals-label">Running Total</div>' . "\n";
echo '                    <div class="sw-console-totals-value" id="sw-manual-totals-display">0 / 0</div>' . "\n";
echo '                </div>' . "\n";
echo '                <div style="text-align:right;font-size:0.82rem;color:#94a3b8;" id="sw-manual-totals-pct"></div>' . "\n";
echo '            </div>' . "\n";
echo '            <div id="sw-manual-questions"></div>' . "\n";
echo '            <div class="sw-console-actions" id="sw-manual-actions">' . "\n";
echo '                <button class="btn btn-success" id="sw-manual-save-btn">' . "\n";
echo '                    <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor"' .
    ' stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"' .
    ' style="display:inline-block;vertical-align:-2px;margin-right:5px;"><polyline points="9 11 12' .
    ' 14 22 4"/><path d="M21 12v7a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h11"/></svg>' . "\n";
echo '                    Save &amp; Release Grades' . "\n";
echo '                </button>' . "\n";
echo '            </div>' . "\n";
echo '        </div>' . "\n";
echo '    </div>' . "\n";
echo '    <!-- AI MARKING CONSOLE OVERLAY -->' . "\n";
echo '    <div class="sw-console-overlay" id="sw-console-overlay">' . "\n";
echo '        <div class="sw-console-panel" id="sw-console-panel">' . "\n";
echo '            <button class="sw-console-close" id="sw-console-close" type="button">&times;</button>' . "\n";
echo '            <div class="sw-console-header">' . "\n";
echo '                <h3 class="sw-console-title">Marking Console</h3>' . "\n";
echo '                <p class="sw-console-student" id="sw-console-student-name"></p>' . "\n";
echo '            </div>' . "\n";
echo '            <div class="sw-console-totals" id="sw-console-totals">' . "\n";
echo '                <div>' . "\n";
echo '                    <div class="sw-console-totals-label">Score</div>' . "\n";
echo '                    <div class="sw-console-totals-value" id="sw-totals-display">0 / 0</div>' . "\n";
echo '                </div>' . "\n";
echo '                <div style="text-align:right;font-size:0.82rem;color:#94a3b8;" id="sw-totals-pct"></div>' . "\n";
echo '            </div>' . "\n";
echo '            <div id="sw-console-questions"></div>' . "\n";
echo '            <div class="sw-console-actions" id="sw-console-actions">' . "\n";
echo '                <button class="btn btn-outline-secondary" id="sw-console-ai-mark-btn">AI Mark This</button>' . "\n";
echo '                <button class="btn btn-warning" id="sw-console-reset-btn">Request Re-answer</button>' . "\n";
echo '                <button class="btn btn-success" id="sw-console-release-btn">Release Grades</button>' . "\n";
echo '            </div>' . "\n";
echo '        </div>' . "\n";
echo '    </div>' . "\n";
echo '</div>' . "\n";
echo '<script>' . "\n";
echo 'document.addEventListener(\'DOMContentLoaded\', function () {' . "\n";
echo '    var CMID          = ';

echo (int)$cm->id;
echo ';' . "\n";
echo '    var WB_SESS       = \'';

echo sesskey();
echo '\';' . "\n";
echo '    var AJAX_URL      = \'';

echo (new moodle_url('/mod/smartworkbook/ajax.php'))->out(false);
echo '\';' . "\n";
echo '    var MANUAL_GRADING = ';

echo $effectivemanualgrading ? 'true' : 'false';
echo ';' . "\n";
echo '    var PLATFORM_MG_ALLOWED = ';

echo $platformmgallowed ? 'true' : 'false';
echo ';' . "\n";
echo '    var OWN_AI        = ';

echo $swownai ? 'true' : 'false';
echo ';' . "\n";
echo '    var OWN_AI_STR    = ';

echo json_encode([
        'convert' => get_string('byok_confirmconvert', 'smartworkbook'),
        'answers' => get_string('byok_confirmanswers', 'smartworkbook'),
        'mark' => get_string('byok_confirmmark', 'smartworkbook'),
        'markall' => get_string('byok_confirmmarkall', 'smartworkbook'),
        'each' => get_string('byok_eachownai', 'smartworkbook'),
    ]);
echo ';' . "\n";
echo '    // HTML-escape untrusted values (student input, names, AI/API text) before' . "\n";
echo '    // inserting into innerHTML or attribute strings.' . "\n";
echo '    function swEsc(s) {' . "\n";
echo '        return String(s === null || s === undefined ? \'\' : s)' . "\n";
echo '            .replace(/&/g, \'&amp;\').replace(/</g, \'&lt;\').replace(/>/g, \'&gt;\')' . "\n";
echo '            .replace(/"/g, \'&quot;\').replace(/\'/g, \'&#39;\');' . "\n";
echo '    }' . "\n";
echo '    function swEscMultiline(s) { return swEsc(s).replace(/\\r?\\n/g, \'<br>\'); }' . "\n";
echo '    function ajax(params, cb) {' . "\n";
echo '        params.sesskey = WB_SESS;' . "\n";
echo '        fetch(AJAX_URL, {' . "\n";
echo '            method: \'POST\',' . "\n";
echo '            headers: {\'Content-Type\': \'application/x-www-form-urlencoded\'},' . "\n";
echo '            body: new URLSearchParams(params)' . "\n";
echo '        }).then(function (r){ return r.json(); }).then(cb).catch(function (e){' .
    ' cb({success:false,error:e.message}); });' . "\n";
echo '    }' . "\n";
echo '    // ---- Load submissions ----' . "\n";
echo '    var STATUS_LABELS = {' . "\n";
echo '        \'draft\':           \'Draft\',' . "\n";
echo '        \'submitted\':       \'Submitted\',' . "\n";
echo '        \'ai_marked\':       \'AI Marked\',' . "\n";
echo '        \'grades_released\': \'Released\',' . "\n";
echo '        \'reanswer\':        \'Re-answer\'' . "\n";
echo '    };' . "\n";
echo '    function loadSubmissions() {' . "\n";
echo '        ajax({action:\'get_submissions\', cmid:CMID}, function (data) {' . "\n";
echo '            var tbody   = document.getElementById(\'sw-sub-tbody\');' . "\n";
echo '            var countEl = document.getElementById(\'sw-sub-count\');' . "\n";
echo '            var statSub = document.getElementById(\'sw-stat-submissions\');' . "\n";
echo '            var statAwt = document.getElementById(\'sw-stat-awaiting\');' . "\n";
echo '            if (!data.success || !data.submissions || data.submissions.length === 0) {' . "\n";
echo '                tbody.innerHTML = \'<tr><td colspan="5"><div class="sw-empty-state"><div' .
    ' class="sw-empty-state-title">No submissions yet</div><div class="sw-empty-state-sub">';

echo get_string('nosubmissions', 'smartworkbook');
echo '</div></div></td></tr>\';' . "\n";
echo '                if (countEl)  countEl.textContent  = \'0 students submitted\';' . "\n";
echo '                if (statSub)  statSub.textContent   = \'0\';' . "\n";
echo '                if (statAwt)  statAwt.textContent   = \'0\';' . "\n";
echo '                return;' . "\n";
echo '            }' . "\n";
echo '            var total    = data.submissions.length;' . "\n";
echo '            var awaiting = data.submissions.filter(function (s){ return s.status === \'submitted\'; }).length;' . "\n";
echo '            if (countEl)  countEl.textContent  = total + \' student\' + (total !== 1 ? \'s\' : \'\');' . "\n";
echo '            if (statSub)  statSub.textContent   = total;' . "\n";
echo '            if (statAwt)  statAwt.textContent   = awaiting;' . "\n";
echo '            tbody.innerHTML = \'\';' . "\n";
echo '            data.submissions.forEach(function (s) {' . "\n";
echo '                var score = (s.totalmarks !== null && s.maxmarks !== null)' . "\n";
echo '                    ? (parseFloat(s.totalmarks).toFixed(1) + \' / \' + parseFloat(s.maxmarks).toFixed(1))' . "\n";
echo '                    : \'&mdash;\';' . "\n";
echo '                var submitted = s.timesubmitted ? new Date(s.timesubmitted *' .
    ' 1000).toLocaleDateString(\'en-AU\') : \'&mdash;\';' . "\n";
echo '                var statusLabel = STATUS_LABELS[s.status] || s.status;' . "\n";
echo '                var actions = \'<div class="sw-action-btns">\';' . "\n";
echo '                if (MANUAL_GRADING) {' . "\n";
echo '                    var gradeLabel = s.status === \'submitted\' ? \'Grade\' : \'Review\';' . "\n";
echo '                    actions += \'<button class="btn btn-sm btn-outline-secondary sw-open-manual"' .
    ' data-sid="\' + s.id + \'" data-name="\' + swEsc(s.name) + \'">\' + gradeLabel + \'</button>\';' . "\n";
echo '                } else {' . "\n";
echo '                    actions += \'<button class="btn btn-sm btn-outline-secondary sw-open-console"' .
    ' data-sid="\' + s.id + \'" data-name="\' + swEsc(s.name) + \'">Review</button>\';' . "\n";
echo '                    if (s.status === \'submitted\') {' . "\n";
echo '                        actions += \'<button class="btn btn-sm btn-primary sw-ai-mark-one" data-sid="\' +' .
    ' s.id + \'">AI Mark</button>\';' . "\n";
echo '                    }' . "\n";
echo '                    if (s.status === \'ai_marked\') {' . "\n";
echo '                        actions += \'<button class="btn btn-sm btn-success sw-release-one" data-sid="\' +' .
    ' s.id + \'">Release</button>\';' . "\n";
echo '                    }' . "\n";
echo '                }' . "\n";
echo '                actions += \'</div>\';' . "\n";
echo '                var tr = document.createElement(\'tr\');' . "\n";
echo '                tr.innerHTML =' . "\n";
echo '                    \'<td class="sw-student-name">\' + swEsc(s.name) + \'</td>\' +' . "\n";
echo '                    \'<td><span class="sw-sub-status sw-sub-status-\' + s.status + \'"><span' .
    ' class="sw-sub-status-dot"></span>\' + statusLabel + \'</span></td>\' +' . "\n";
echo '                    \'<td class="sw-score-cell">\' + score + \'</td>\' +' . "\n";
echo '                    \'<td>\' + submitted + \'</td>\' +' . "\n";
echo '                    \'<td>\' + actions + \'</td>\';' . "\n";
echo '                tbody.appendChild(tr);' . "\n";
echo '            });' . "\n";
echo '            // Bind events' . "\n";
echo '            tbody.querySelectorAll(\'.sw-open-console\').forEach(function (btn) {' . "\n";
echo '                btn.addEventListener(\'click\', function () { openConsole(btn.dataset.sid, btn.dataset.name); });' . "\n";
echo '            });' . "\n";
echo '            tbody.querySelectorAll(\'.sw-open-manual\').forEach(function (btn) {' . "\n";
echo '                btn.addEventListener(\'click\', function ()' .
    ' { openManualConsole(btn.dataset.sid, btn.dataset.name); });' . "\n";
echo '            });' . "\n";
echo '            tbody.querySelectorAll(\'.sw-ai-mark-one\').forEach(function (btn) {' . "\n";
echo '                btn.addEventListener(\'click\', function () { aiMarkOne(btn.dataset.sid, btn); });' . "\n";
echo '            });' . "\n";
echo '            tbody.querySelectorAll(\'.sw-release-one\').forEach(function (btn) {' . "\n";
echo '                btn.addEventListener(\'click\', function () { releaseOne(btn.dataset.sid, btn); });' . "\n";
echo '            });' . "\n";
echo '        });' . "\n";
echo '    }' . "\n";
echo '    loadSubmissions();' . "\n";
echo '    // ---- How-to quick start card ----' . "\n";
echo '    (function () {' . "\n";
echo '        var card      = document.getElementById(\'sw-howto-card\');' . "\n";
echo '        var body      = document.getElementById(\'sw-howto-body\');' . "\n";
echo '        var toggle    = document.getElementById(\'sw-howto-toggle\');' . "\n";
echo '        var chevron   = document.getElementById(\'sw-howto-chevron\');' . "\n";
echo '        var dismissBtn = document.getElementById(\'sw-howto-dismiss\');' . "\n";
echo '        if (!card || !body || !toggle) return;' . "\n";
echo '        var lsKey = \'sw_howto_dismissed_\' + CMID;' . "\n";
echo '        function collapse() {' . "\n";
echo '            body.classList.add(\'sw-howto-body-hidden\');' . "\n";
echo '            chevron.classList.add(\'sw-howto-chevron-collapsed\');' . "\n";
echo '            toggle.setAttribute(\'aria-expanded\', \'false\');' . "\n";
echo '        }' . "\n";
echo '        function expand() {' . "\n";
echo '            body.classList.remove(\'sw-howto-body-hidden\');' . "\n";
echo '            chevron.classList.remove(\'sw-howto-chevron-collapsed\');' . "\n";
echo '            toggle.setAttribute(\'aria-expanded\', \'true\');' . "\n";
echo '        }' . "\n";
echo '        // Check if permanently dismissed' . "\n";
echo '        try {' . "\n";
echo '            if (localStorage.getItem(lsKey) === \'1\') {' . "\n";
echo '                card.style.display = \'none\';' . "\n";
echo '                return;' . "\n";
echo '            }' . "\n";
echo '        } catch(e) {}' . "\n";
echo '        toggle.addEventListener(\'click\', function (e) {' . "\n";
echo '            if (e.target === dismissBtn) return; // handled separately' . "\n";
echo '            if (body.classList.contains(\'sw-howto-body-hidden\')) {' . "\n";
echo '                expand();' . "\n";
echo '            } else {' . "\n";
echo '                collapse();' . "\n";
echo '            }' . "\n";
echo '        });' . "\n";
echo '        toggle.addEventListener(\'keydown\', function (e) {' . "\n";
echo '            if (e.keyCode === 13 || e.keyCode === 32) {' . "\n";
echo '                e.preventDefault();' . "\n";
echo '                toggle.click();' . "\n";
echo '            }' . "\n";
echo '        });' . "\n";
echo '        if (dismissBtn) {' . "\n";
echo '            dismissBtn.addEventListener(\'click\', function (e) {' . "\n";
echo '                e.stopPropagation();' . "\n";
echo '                try { localStorage.setItem(lsKey, \'1\'); } catch(ex) {}' . "\n";
echo '                card.style.display = \'none\';' . "\n";
echo '            });' . "\n";
echo '        }' . "\n";
echo '    })();' . "\n";
echo '    // ---- File upload + conversion ----' . "\n";
echo '    var fileInput   = document.getElementById(\'sw-file-input\');' . "\n";
echo '    var fileChosen  = document.getElementById(\'sw-file-chosen\');' . "\n";
echo '    var convertBtn  = document.getElementById(\'sw-convert-btn\');' . "\n";
echo '    var progress    = document.getElementById(\'sw-progress\');' . "\n";
echo '    var progressBar = document.getElementById(\'sw-progress-bar\');' . "\n";
echo '    var progressLbl = document.getElementById(\'sw-progress-label\');' . "\n";
echo '    var chosenFile  = null;' . "\n";
echo '    var MAX_UPLOAD_BYTES = 40 * 1024 * 1024; // 40 MB raw — becomes ~53 MB base64, safely under 50 MB' .
    ' server JSON limit' . "\n";
echo '    var fileChosenWrap = document.getElementById(\'sw-file-chosen-wrap\');' . "\n";
echo '    var dropZone       = document.getElementById(\'sw-drop-zone\');' . "\n";
echo '    function showFileChosen(file) {' . "\n";
echo '        if (file.size > MAX_UPLOAD_BYTES) {' . "\n";
echo '            fileChosenWrap.style.display = \'flex\';' . "\n";
echo '            fileChosen.style.color = \'#ef4444\';' . "\n";
echo '            fileChosen.textContent = \'File too large: \' + (file.size / 1024 / 1024).toFixed(1) + \' MB.' .
    ' Max 40 MB.\';' . "\n";
echo '            convertBtn.style.display = \'none\';' . "\n";
echo '            chosenFile = null;' . "\n";
echo '            fileInput.value = \'\';' . "\n";
echo '            return;' . "\n";
echo '        }' . "\n";
echo '        chosenFile = file;' . "\n";
echo '        fileChosenWrap.style.display = \'flex\';' . "\n";
echo '        fileChosen.style.color = \'\';' . "\n";
echo '        fileChosen.textContent = file.name + \' (\' + (file.size / 1024 / 1024).toFixed(1) + \' MB)\';' . "\n";
echo '        convertBtn.style.display = \'\';' . "\n";
echo '    }' . "\n";
echo '    fileInput.addEventListener(\'change\', function () {' . "\n";
echo '        if (fileInput.files.length === 0) return;' . "\n";
echo '        showFileChosen(fileInput.files[0]);' . "\n";
echo '    });' . "\n";
echo '    if (dropZone) {' . "\n";
echo '        dropZone.addEventListener(\'dragover\', function (e) {' . "\n";
echo '            e.preventDefault();' . "\n";
echo '            dropZone.classList.add(\'sw-drag-over\');' . "\n";
echo '        });' . "\n";
echo '        dropZone.addEventListener(\'dragleave\', function (e) {' . "\n";
echo '            if (!dropZone.contains(e.relatedTarget)) {' . "\n";
echo '                dropZone.classList.remove(\'sw-drag-over\');' . "\n";
echo '            }' . "\n";
echo '        });' . "\n";
echo '        dropZone.addEventListener(\'drop\', function (e) {' . "\n";
echo '            e.preventDefault();' . "\n";
echo '            dropZone.classList.remove(\'sw-drag-over\');' . "\n";
echo '            var files = e.dataTransfer && e.dataTransfer.files;' . "\n";
echo '            if (files && files.length > 0) {' . "\n";
echo '                showFileChosen(files[0]);' . "\n";
echo '            }' . "\n";
echo '        });' . "\n";
echo '    }' . "\n";
echo '    if (convertBtn) {' . "\n";
echo '        convertBtn.addEventListener(\'click\', function () {' . "\n";
echo '            if (!chosenFile) return;' . "\n";
echo '            var ext = chosenFile.name.split(\'.\').pop().toLowerCase();' . "\n";
echo '            if (ext !== \'docx\' && ext !== \'pdf\') {' . "\n";
echo '                alert(\'';

echo addslashes(get_string("error_filetype", "smartworkbook"));
echo '\');' . "\n";
echo '                return;' . "\n";
echo '            }' . "\n";
echo '            if (!confirm(OWN_AI && ext === \'docx\' ? OWN_AI_STR.convert' . "\n";
echo '                : \'This will use 15 credits to convert your workbook with AI. Continue?\')) return;' . "\n";
echo '            convertBtn.disabled = true;' . "\n";
echo '            convertBtn.innerHTML = \'<span class="sw-spinner"></span> Converting...\';' . "\n";
echo '            progress.style.display = \'block\';' . "\n";
echo '            progressLbl.textContent = \'Reading file...\';' . "\n";
echo '            progressBar.style.width = \'10%\';' . "\n";
echo '            var reader = new FileReader();' . "\n";
echo '            reader.onload = function (e) {' . "\n";
echo '                progressLbl.textContent = \'Sending to AI...\';' . "\n";
echo '                progressBar.style.width = \'30%\';' . "\n";
echo '                // Chunked base64 encoding — String.fromCharCode.apply() hits' . "\n";
echo '                // V8\'s call-stack limit for files > ~65 KB and silently truncates.' . "\n";
echo '                var _bytes = new Uint8Array(e.target.result);' . "\n";
echo '                var _str   = \'\';' . "\n";
echo '                var _CHUNK = 32768;' . "\n";
echo '                for (var _j = 0; _j < _bytes.length; _j += _CHUNK) {' . "\n";
echo '                    _str += String.fromCharCode.apply(null, _bytes.subarray(_j, Math.min(_j + _CHUNK,' .
    ' _bytes.length)));' . "\n";
echo '                }' . "\n";
echo '                var b64 = btoa(_str);' . "\n";
echo '                var form = new FormData();' . "\n";
echo '                form.append(\'action\', \'convert\');' . "\n";
echo '                form.append(\'cmid\', CMID);' . "\n";
echo '                form.append(\'sesskey\', WB_SESS);' . "\n";
echo '                form.append(\'filename\', chosenFile.name);' . "\n";
echo '                form.append(\'filecontent\', b64);' . "\n";
echo '                progressBar.style.width = \'50%\';' . "\n";
echo '                progressLbl.textContent = \'AI is analysing your workbook...\';' . "\n";
echo '                fetch(AJAX_URL, {method:\'POST\', body: new URLSearchParams(Object.fromEntries(form.entries()))})' . "\n";
echo '                    .then(function (r){ return r.json(); })' . "\n";
echo '                    .then(function (data) {' . "\n";
echo '                        progressBar.style.width = \'100%\';' . "\n";
echo '                        if (data.success) {' . "\n";
echo '                            progressLbl.textContent = data.count + \' questions detected. Reloading...\';' . "\n";
echo '                            setTimeout(function (){ window.location.reload(); }, 1200);' . "\n";
echo '                        } else {' . "\n";
echo '                            progressLbl.textContent = \'Error: \' + (data.error || \'Conversion failed.\');' . "\n";
echo '                            progressBar.style.background = \'#ef4444\';' . "\n";
echo '                            convertBtn.disabled = false;' . "\n";
echo '                            convertBtn.innerHTML = \'Retry Conversion\';' . "\n";
echo '                        }' . "\n";
echo '                    });' . "\n";
echo '            };' . "\n";
echo '            reader.readAsArrayBuffer(chosenFile);' . "\n";
echo '        });' . "\n";
echo '    }' . "\n";
echo '    // ---- Generate model answers ----' . "\n";
echo '    var genBtn = document.getElementById(\'sw-gen-answers-btn\');' . "\n";
echo '    if (genBtn) {' . "\n";
echo '        genBtn.addEventListener(\'click\', function () {' . "\n";
echo '            if (!confirm(OWN_AI ? OWN_AI_STR.answers : \'Generate model answers for all questions? This' .
    ' uses 3 credits.\')) return;' . "\n";
echo '            genBtn.disabled = true;' . "\n";
echo '            genBtn.innerHTML = \'<span class="sw-spinner sw-spinner-dark"></span> Generating...\';' . "\n";
echo '            ajax({action:\'generate_model_answers\', cmid:CMID}, function (data) {' . "\n";
echo '                genBtn.disabled = false;' . "\n";
echo '                genBtn.textContent = \'Generate Model Answers\';' . "\n";
echo '                if (data.success) {' . "\n";
echo '                    genBtn.textContent = data.count + \' answers generated. Reloading...\';' . "\n";
echo '                    setTimeout(function (){ window.location.reload(); }, 800);' . "\n";
echo '                } else {' . "\n";
echo '                    alert(\'Error: \' + (data.error || \'Generation failed.\'));' . "\n";
echo '                }' . "\n";
echo '            });' . "\n";
echo '        });' . "\n";
echo '    }' . "\n";
echo '    // ---- Drag-to-reorder ----' . "\n";
echo '    (function () {' . "\n";
echo '        var list = document.getElementById(\'sw-q-list\');' . "\n";
echo '        if (!list) return;' . "\n";
echo '        var dragging = null;' . "\n";
echo '        list.addEventListener(\'dragstart\', function (e) {' . "\n";
echo '            var li = e.target.closest(\'li.sw-q-item\');' . "\n";
echo '            if (!li) return;' . "\n";
echo '            dragging = li;' . "\n";
echo '            li.classList.add(\'sw-q-dragging\');' . "\n";
echo '            e.dataTransfer.effectAllowed = \'move\';' . "\n";
echo '        });' . "\n";
echo '        list.addEventListener(\'dragend\', function () {' . "\n";
echo '            if (dragging) dragging.classList.remove(\'sw-q-dragging\');' . "\n";
echo '            dragging = null;' . "\n";
echo '            list.querySelectorAll(\'.sw-q-drop-over\').forEach(function (el) {' . "\n";
echo '                el.classList.remove(\'sw-q-drop-over\');' . "\n";
echo '            });' . "\n";
echo '            renumberItems();' . "\n";
echo '        });' . "\n";
echo '        list.addEventListener(\'dragover\', function (e) {' . "\n";
echo '            e.preventDefault();' . "\n";
echo '            e.dataTransfer.dropEffect = \'move\';' . "\n";
echo '            var target = e.target.closest(\'li.sw-q-item\');' . "\n";
echo '            if (!target || target === dragging) return;' . "\n";
echo '            list.querySelectorAll(\'.sw-q-drop-over\').forEach(function (el) {' . "\n";
echo '                el.classList.remove(\'sw-q-drop-over\');' . "\n";
echo '            });' . "\n";
echo '            target.classList.add(\'sw-q-drop-over\');' . "\n";
echo '            var rect = target.getBoundingClientRect();' . "\n";
echo '            var mid  = rect.top + rect.height / 2;' . "\n";
echo '            if (e.clientY < mid) {' . "\n";
echo '                list.insertBefore(dragging, target);' . "\n";
echo '            } else {' . "\n";
echo '                list.insertBefore(dragging, target.nextSibling);' . "\n";
echo '            }' . "\n";
echo '        });' . "\n";
echo '        list.addEventListener(\'dragleave\', function (e) {' . "\n";
echo '            var target = e.target.closest(\'li.sw-q-item\');' . "\n";
echo '            if (target) target.classList.remove(\'sw-q-drop-over\');' . "\n";
echo '        });' . "\n";
echo '        list.addEventListener(\'drop\', function (e) {' . "\n";
echo '            e.preventDefault();' . "\n";
echo '        });' . "\n";
echo '        function renumberItems() {' . "\n";
echo '            var qn = 0;' . "\n";
echo '            list.querySelectorAll(\'.sw-q-item\').forEach(function (li) {' . "\n";
echo '                var badge = li.querySelector(\'.sw-q-item-num\');' . "\n";
echo '                if (!badge) return;' . "\n";
echo '                var sel = li.querySelector(\'.sw-q-type-select\');' . "\n";
echo '                var qt = sel ? sel.value : (li.dataset.qtype || \'\');' . "\n";
echo '                if (qt === \'dochtml\') {' . "\n";
echo '                    badge.textContent = \'SEC\';' . "\n";
echo '                } else if (qt === \'heading\') {' . "\n";
echo '                    badge.textContent = \'HDG\';' . "\n";
echo '                } else if (qt === \'image\') {' . "\n";
echo '                    badge.textContent = \'IMG\';' . "\n";
echo '                } else if (qt === \'video\') {' . "\n";
echo '                    badge.textContent = \'VID\';' . "\n";
echo '                } else {' . "\n";
echo '                    qn++;' . "\n";
echo '                    badge.textContent = \'Q\' + qn;' . "\n";
echo '                }' . "\n";
echo '            });' . "\n";
echo '        }' . "\n";
echo '        // Re-number when type changes too' . "\n";
echo '        list.addEventListener(\'change\', function (e) {' . "\n";
echo '            if (e.target.classList.contains(\'sw-q-type-select\')) {' . "\n";
echo '                var li = e.target.closest(\'li.sw-q-item\');' . "\n";
echo '                if (li) li.dataset.qtype = e.target.value;' . "\n";
echo '                renumberItems();' . "\n";
echo '            }' . "\n";
echo '        });' . "\n";
echo '    })();' . "\n";
echo '    // ---- Delete question ----' . "\n";
echo '    (function () {' . "\n";
echo '        var list = document.getElementById(\'sw-q-list\');' . "\n";
echo '        if (!list) return;' . "\n";
echo '        list.addEventListener(\'click\', function (e) {' . "\n";
echo '            var btn = e.target.closest(\'.sw-q-delete-btn\');' . "\n";
echo '            if (!btn) return;' . "\n";
echo '            var li  = btn.closest(\'li.sw-q-item\');' . "\n";
echo '            if (!li) return;' . "\n";
echo '            var qid = btn.dataset.qid;' . "\n";
echo '            if (!confirm(\'Delete this row? This cannot be undone.\')) return;' . "\n";
echo '            btn.disabled = true;' . "\n";
echo '            ajax({action:\'delete_question\', cmid:CMID, qid:qid}, function (data) {' . "\n";
echo '                if (data.success) {' . "\n";
echo '                    li.style.transition = \'opacity 0.2s\';' . "\n";
echo '                    li.style.opacity = \'0\';' . "\n";
echo '                    setTimeout(function () {' . "\n";
echo '                        li.parentNode && li.parentNode.removeChild(li);' . "\n";
echo '                        // renumber — matches renumberItems() logic above' . "\n";
echo '                        var qn = 0;' . "\n";
echo '                        document.querySelectorAll(\'#sw-q-list .sw-q-item\').forEach(function (row) {' . "\n";
echo '                            var badge = row.querySelector(\'.sw-q-item-num\');' . "\n";
echo '                            if (!badge) return;' . "\n";
echo '                            var sel  = row.querySelector(\'.sw-q-type-select\');' . "\n";
echo '                            var qt   = (sel ? sel.value : null) || row.dataset.qtype || \'\';' . "\n";
echo '                            if (qt === \'dochtml\') { badge.textContent = \'SEC\'; }' . "\n";
echo '                            else if (qt === \'heading\') { badge.textContent = \'HDG\'; }' . "\n";
echo '                            else if (qt === \'image\') { badge.textContent = \'IMG\'; }' . "\n";
echo '                            else if (qt === \'video\') { badge.textContent = \'VID\'; }' . "\n";
echo '                            else { badge.textContent = \'Q\' + (++qn); }' . "\n";
echo '                        });' . "\n";
echo '                    }, 220);' . "\n";
echo '                } else {' . "\n";
echo '                    btn.disabled = false;' . "\n";
echo '                    alert(\'Could not delete: \' + (data.error || \'unknown error\'));' . "\n";
echo '                }' . "\n";
echo '            });' . "\n";
echo '        });' . "\n";
echo '    })();' . "\n";
echo '    // ---- Add Question button ----' . "\n";
echo '    var addQBtn = document.getElementById(\'sw-add-question-btn\');' . "\n";
echo '    if (addQBtn) {' . "\n";
echo '        addQBtn.addEventListener(\'click\', function () {' . "\n";
echo '            addQBtn.disabled = true;' . "\n";
echo '            addQBtn.textContent = \'Adding...\';' . "\n";
echo '            ajax({action: \'add_question\', cmid: CMID}, function (data) {' . "\n";
echo '                if (data.success) {' . "\n";
echo '                    window.location.reload();' . "\n";
echo '                } else {' . "\n";
echo '                    addQBtn.disabled = false;' . "\n";
echo '                    addQBtn.textContent = \'+ Add Question\';' . "\n";
echo '                    alert(\'Could not add question: \' + (data.error || \'unknown error\'));' . "\n";
echo '                }' . "\n";
echo '            });' . "\n";
echo '        });' . "\n";
echo '    }' . "\n";
echo '    // ---- Save questions (text, type, label, marks, model answer, rubric, order) ----' . "\n";
echo '    var saveQBtn = document.getElementById(\'sw-save-questions-btn\');' . "\n";
echo '    if (saveQBtn) {' . "\n";
echo '        saveQBtn.addEventListener(\'click\', function () {' . "\n";
echo '            var items = document.querySelectorAll(\'#sw-q-list .sw-q-item\');' . "\n";
echo '            var questions = [];' . "\n";
echo '            items.forEach(function (item) {' . "\n";
echo '                var qid        = item.dataset.qid;' . "\n";
echo '                var typeSelect = item.querySelector(\'.sw-q-type-select\');' . "\n";
echo '                var labelInput = item.querySelector(\'.sw-q-label-input\');' . "\n";
echo '                var textInput  = item.querySelector(\'.sw-q-text-input\');' . "\n";
echo '                var marksInput = item.querySelector(\'.sw-q-item-marks-input\');' . "\n";
echo '                var modelInput = item.querySelector(\'.sw-q-model-input\');' . "\n";
echo '                var rubricInput = item.querySelector(\'.sw-q-rubric-input\');' . "\n";
echo '                var qtype = typeSelect ? typeSelect.value : item.dataset.qtype;' . "\n";
echo '                // For table type: serialize visual builder; for others: use textarea value.' . "\n";
echo '                var modelAnswerVal = \'\';' . "\n";
echo '                if (qtype === \'table\' && window._swSerializeTable) {' . "\n";
echo '                    modelAnswerVal = window._swSerializeTable(item) || (modelInput ? modelInput.value : \'\');' . "\n";
echo '                } else {' . "\n";
echo '                    modelAnswerVal = modelInput ? modelInput.value : \'\';' . "\n";
echo '                }' . "\n";
echo '                // For image/video types the questiontext lives in dedicated inputs, not the RTE.' . "\n";
echo '                var questiontextVal = \'\';' . "\n";
echo '                if (qtype === \'image\') {' . "\n";
echo '                    var imgData = item.querySelector(\'.sw-img-data-input\');' . "\n";
echo '                    questiontextVal = imgData ? imgData.value : \'\';' . "\n";
echo '                } else if (qtype === \'video\') {' . "\n";
echo '                    var vidUrl = item.querySelector(\'.sw-video-url-input\');' . "\n";
echo '                    questiontextVal = vidUrl ? vidUrl.value.trim() : \'\';' . "\n";
echo '                } else {' . "\n";
echo '                    questiontextVal = textInput ? (textInput.innerHTML || \'\') : \'\';' . "\n";
echo '                }' . "\n";
echo '                questions.push({' . "\n";
echo '                    id:           qid,' . "\n";
echo '                    qtype:        qtype,' . "\n";
echo '                    label:        labelInput  ? labelInput.value            : \'\',' . "\n";
echo '                    questiontext: questiontextVal,' . "\n";
echo '                    marks:        marksInput  ? (parseFloat(marksInput.value) || 1) : 1,' . "\n";
echo '                    model_answer: modelAnswerVal,' . "\n";
echo '                    rubric_notes: rubricInput ? rubricInput.value           : \'\',' . "\n";
echo '                });' . "\n";
echo '            });' . "\n";
echo '            saveQBtn.disabled = true;' . "\n";
echo '            saveQBtn.innerHTML = \'<span class="sw-spinner sw-spinner-dark"></span> Saving...\';' . "\n";
echo '            ajax({action:\'save_questions\', cmid:CMID, questions:JSON.stringify(questions)}, function (data) {' . "\n";
echo '                saveQBtn.disabled = false;' . "\n";
echo '                saveQBtn.textContent = data.success ? \'Saved!\' : \'Save Failed\';' . "\n";
echo '                setTimeout(function (){ saveQBtn.textContent = \'Save Changes\'; }, 2000);' . "\n";
echo '            });' . "\n";
echo '        });' . "\n";
echo '    }' . "\n";
echo '    // ---- RTE toolbar binding (question text contenteditable) ----' . "\n";
echo '    (function () {' . "\n";
echo '        function bindRteToolbar(wrap) {' . "\n";
echo '            var editor  = wrap.querySelector(\'.sw-q-rte-editor\');' . "\n";
echo '            var toolbar = wrap.querySelector(\'.sw-rte-toolbar\');' . "\n";
echo '            if (!editor || !toolbar) { return; }' . "\n";
echo '            // Toolbar button clicks — preventDefault keeps focus in editor.' . "\n";
echo '            toolbar.querySelectorAll(\'.sw-rte-btn[data-cmd]\').forEach(function (btn) {' . "\n";
echo '                btn.addEventListener(\'mousedown\', function (e) {' . "\n";
echo '                    e.preventDefault();' . "\n";
echo '                    var cmd = btn.dataset.cmd;' . "\n";
echo '                    var val = btn.dataset.val || null;' . "\n";
echo '                    document.execCommand(cmd, false, val);' . "\n";
echo '                    editor.focus();' . "\n";
echo '                });' . "\n";
echo '            });' . "\n";
echo '            // Colour picker — fires on input so live preview works.' . "\n";
echo '            var colorInput = toolbar.querySelector(\'.sw-rte-color-input\');' . "\n";
echo '            if (colorInput) {' . "\n";
echo '                colorInput.addEventListener(\'input\', function () {' . "\n";
echo '                    document.execCommand(\'foreColor\', false, colorInput.value);' . "\n";
echo '                    editor.focus();' . "\n";
echo '                });' . "\n";
echo '            }' . "\n";
echo '            // Focus styling — add/remove class on the wrapper.' . "\n";
echo '            editor.addEventListener(\'focus\', function () {' . "\n";
echo '                wrap.classList.add(\'sw-rte-focused\');' . "\n";
echo '            });' . "\n";
echo '            editor.addEventListener(\'blur\', function (e) {' . "\n";
echo '                // Don\'t remove focus class when the user clicks a toolbar button.' . "\n";
echo '                if (toolbar.contains(e.relatedTarget)) { return; }' . "\n";
echo '                wrap.classList.remove(\'sw-rte-focused\');' . "\n";
echo '            });' . "\n";
echo '            // Placeholder via data-placeholder attribute.' . "\n";
echo '            function updatePlaceholder() {' . "\n";
echo '                if (editor.innerHTML === \'\' || editor.innerHTML === \'<br>\') {' . "\n";
echo '                    editor.classList.add(\'sw-rte-empty\');' . "\n";
echo '                } else {' . "\n";
echo '                    editor.classList.remove(\'sw-rte-empty\');' . "\n";
echo '                }' . "\n";
echo '            }' . "\n";
echo '            editor.addEventListener(\'input\', updatePlaceholder);' . "\n";
echo '            updatePlaceholder();' . "\n";
echo '        }' . "\n";
echo '        document.querySelectorAll(\'.sw-q-rte-wrap\').forEach(bindRteToolbar);' . "\n";
echo '    })();' . "\n";
echo '    // ---- Image zone: paste, drag-drop, file upload ----' . "\n";
echo '    (function () {' . "\n";
echo '        function loadImageFile(file, imgZone) {' . "\n";
echo '            if (!file || !file.type.match(/^image\\//)) { return; }' . "\n";
echo '            var reader = new FileReader();' . "\n";
echo '            reader.onload = function (e) {' . "\n";
echo '                var dataUri = e.target.result;' . "\n";
echo '                var preview = imgZone.querySelector(\'.sw-img-preview\');' . "\n";
echo '                var hidden  = imgZone.querySelector(\'.sw-img-data-input\');' . "\n";
echo '                var status  = imgZone.querySelector(\'.sw-img-status\');' . "\n";
echo '                if (preview) { preview.src = dataUri; preview.style.display = \'block\'; }' . "\n";
echo '                if (hidden)  { hidden.value = dataUri; }' . "\n";
echo '                if (status)  { status.textContent = \'Image loaded (\\u2713)\'; }' . "\n";
echo '            };' . "\n";
echo '            reader.readAsDataURL(file);' . "\n";
echo '        }' . "\n";
echo '        function bindImgZone(zone) {' . "\n";
echo '            var pasteArea  = zone.querySelector(\'.sw-img-paste-area\');' . "\n";
echo '            var fileInput  = zone.querySelector(\'.sw-img-file-input\');' . "\n";
echo '            // Paste from clipboard (must click area first to focus it)' . "\n";
echo '            if (pasteArea) {' . "\n";
echo '                pasteArea.addEventListener(\'paste\', function (e) {' . "\n";
echo '                    var items = (e.clipboardData || e.originalEvent.clipboardData).items;' . "\n";
echo '                    for (var i = 0; i < items.length; i++) {' . "\n";
echo '                        if (items[i].kind === \'file\') {' . "\n";
echo '                            loadImageFile(items[i].getAsFile(), zone);' . "\n";
echo '                            e.preventDefault();' . "\n";
echo '                            return;' . "\n";
echo '                        }' . "\n";
echo '                    }' . "\n";
echo '                });' . "\n";
echo '                // Global paste fires when pasteArea is focused' . "\n";
echo '                pasteArea.addEventListener(\'dragover\', function (e) { e.preventDefault(); });' . "\n";
echo '                pasteArea.addEventListener(\'drop\', function (e) {' . "\n";
echo '                    e.preventDefault();' . "\n";
echo '                    var files = e.dataTransfer.files;' . "\n";
echo '                    if (files.length) { loadImageFile(files[0], zone); }' . "\n";
echo '                });' . "\n";
echo '            }' . "\n";
echo '            // File picker' . "\n";
echo '            if (fileInput) {' . "\n";
echo '                fileInput.addEventListener(\'change\', function () {' . "\n";
echo '                    if (fileInput.files.length) { loadImageFile(fileInput.files[0], zone); }' . "\n";
echo '                });' . "\n";
echo '            }' . "\n";
echo '        }' . "\n";
echo '        document.querySelectorAll(\'.sw-img-zone\').forEach(bindImgZone);' . "\n";
echo '    })();' . "\n";
echo '    // ---- Video zone: YouTube URL + live preview ----' . "\n";
echo '    (function () {' . "\n";
echo '        function ytIdFromUrl(url) {' . "\n";
echo '            var m =' .
    ' url.match(/(?:youtube\\.com\\/(?:watch\\?(?:[^&\\s]*&)*v=|embed\\/|shorts\\/)|youtu\\.be\\/)([A-Za-z0-9_\\-]{11})/);' . "\n";
echo '            return m ? m[1] : null;' . "\n";
echo '        }' . "\n";
echo '        function bindVidZone(zone) {' . "\n";
echo '            var input   = zone.querySelector(\'.sw-video-url-input\');' . "\n";
echo '            var preview = zone.querySelector(\'.sw-video-preview\');' . "\n";
echo '            if (!input || !preview) { return; }' . "\n";
echo '            input.addEventListener(\'input\', function () {' . "\n";
echo '                var vid = ytIdFromUrl(input.value.trim());' . "\n";
echo '                if (vid) {' . "\n";
echo '                    preview.innerHTML =' . "\n";
echo '                        \'<div class="sw-video-responsive">\' +' . "\n";
echo '                        \'<iframe class="sw-youtube-embed" src="https://www.youtube.com/embed/\' + vid +' .
    ' \'" frameborder="0" allowfullscreen></iframe>\' +' . "\n";
echo '                        \'</div>\';' . "\n";
echo '                } else {' . "\n";
echo '                    preview.innerHTML = \'\';' . "\n";
echo '                }' . "\n";
echo '            });' . "\n";
echo '        }' . "\n";
echo '        document.querySelectorAll(\'.sw-video-zone\').forEach(bindVidZone);' . "\n";
echo '    })();' . "\n";
echo '    // ---- Structured Table Builder ----' . "\n";
echo '    (function () {' . "\n";
echo '        var DEFAULT_HDR_BG = \'#334155\';' . "\n";
echo '        function escH(s) {' . "\n";
echo '            return String(s ||' .
    ' \'\').replace(/&/g,\'&amp;\').replace(/</g,\'&lt;\').replace(/>/g,\'&gt;\').replace(/"/g,\'&quot;\');' . "\n";
echo '        }' . "\n";
echo '        function newTable(cols, rows) {' . "\n";
echo '            var headers = [];' . "\n";
echo '            for (var c = 0; c < cols; c++) { headers.push(\'Column \' + (c + 1)); }' . "\n";
echo '            var rowsArr = [];' . "\n";
echo '            for (var r = 0; r < rows; r++) {' . "\n";
echo '                var row = [];' . "\n";
echo '                for (var c = 0; c < cols; c++) { row.push({v: \'\', e: c > 0}); }' . "\n";
echo '                rowsArr.push(row);' . "\n";
echo '            }' . "\n";
echo '            return {sw_table: true, header_bg: DEFAULT_HDR_BG, headers: headers, rows: rowsArr};' . "\n";
echo '        }' . "\n";
echo '        function renderGrid(questionItem) {' . "\n";
echo '            var teWrap  = questionItem.querySelector(\'.sw-te-wrap\');' . "\n";
echo '            if (!teWrap || !teWrap._swTable) { return; }' . "\n";
echo '            var tbl     = teWrap._swTable;' . "\n";
echo '            var hdrBg   = tbl.header_bg || DEFAULT_HDR_BG;' . "\n";
echo '            var numCols = tbl.headers.length;' . "\n";
echo '            // Update colour picker to match stored colour.' . "\n";
echo '            var colorInp = questionItem.querySelector(\'.sw-te-hdr-color\');' . "\n";
echo '            if (colorInp) { colorInp.value = hdrBg; }' . "\n";
echo '            var html = \'<table class="sw-te-grid">\';' . "\n";
echo '            // Header row' . "\n";
echo '            html += \'<thead><tr>\';' . "\n";
echo '            html += \'<td class="sw-te-corner" style="background:\' + escH(hdrBg) + \'"></td>\';' . "\n";
echo '            for (var ci = 0; ci < numCols; ci++) {' . "\n";
echo '                html += \'<th class="sw-te-th" style="background:\' + escH(hdrBg) + \'">\';' . "\n";
echo '                html += \'<input class="sw-te-hdr-inp" data-col="\' + ci + \'" value="\' +' .
    ' escH(tbl.headers[ci]) + \'" placeholder="Col \' + (ci + 1) + \'">\';' . "\n";
echo '                html += \'</th>\';' . "\n";
echo '            }' . "\n";
echo '            html += \'</tr></thead>\';' . "\n";
echo '            // Data rows' . "\n";
echo '            html += \'<tbody>\';' . "\n";
echo '            for (var ri = 0; ri < tbl.rows.length; ri++) {' . "\n";
echo '                var row = tbl.rows[ri];' . "\n";
echo '                html += \'<tr>\';' . "\n";
echo '                html += \'<td class="sw-te-row-ctrl">\';' . "\n";
echo '                html += \'<button type="button" class="sw-te-del-row-btn" data-row="\' + ri + \'"' .
    ' title="Remove row">&#215;</button>\';' . "\n";
echo '                html += \'</td>\';' . "\n";
echo '                for (var ci2 = 0; ci2 < row.length; ci2++) {' . "\n";
echo '                    var cell = row[ci2];' . "\n";
echo '                    var editable = !!cell.e;' . "\n";
echo '                    html += \'<td class="sw-te-cell \' + (editable ? \'sw-te-cell-edit\' :' .
    ' \'sw-te-cell-fixed\') + \'">\';' . "\n";
echo '                    html += \'<input class="sw-te-cell-inp" data-row="\' + ri + \'" data-col="\' + ci2 + \'"\'' . "\n";
echo '                        + \' value="\' + escH(cell.v || \'\') + \'"\'' . "\n";
echo '                        + \' placeholder="\' + (editable ? \'Student fills\\u2026\' : \'Pre-filled' .
    ' value\\u2026\') + \'">\';' . "\n";
echo '                    html += \'<button type="button" class="sw-te-toggle-btn" data-row="\' + ri + \'"' .
    ' data-col="\' + ci2 + \'"\'' . "\n";
echo '                        + \' title="\' + (editable ? \'Make pre-filled\' : \'Make student-editable\') + \'">\';' . "\n";
echo '                    html += editable ? \'&#9999;\' : \'&#128274;\';' . "\n";
echo '                    html += \'</button>\';' . "\n";
echo '                    html += \'</td>\';' . "\n";
echo '                }' . "\n";
echo '                html += \'</tr>\';' . "\n";
echo '            }' . "\n";
echo '            html += \'</tbody></table>\';' . "\n";
echo '            teWrap.innerHTML = html;' . "\n";
echo '            // Bind header inputs' . "\n";
echo '            teWrap.querySelectorAll(\'.sw-te-hdr-inp\').forEach(function (inp) {' . "\n";
echo '                inp.addEventListener(\'input\', function () {' . "\n";
echo '                    tbl.headers[parseInt(inp.dataset.col, 10)] = inp.value;' . "\n";
echo '                });' . "\n";
echo '            });' . "\n";
echo '            // Bind cell inputs' . "\n";
echo '            teWrap.querySelectorAll(\'.sw-te-cell-inp\').forEach(function (inp) {' . "\n";
echo '                inp.addEventListener(\'input\', function () {' . "\n";
echo '                    tbl.rows[parseInt(inp.dataset.row, 10)][parseInt(inp.dataset.col, 10)].v = inp.value;' . "\n";
echo '                });' . "\n";
echo '            });' . "\n";
echo '            // Toggle lock/edit' . "\n";
echo '            teWrap.querySelectorAll(\'.sw-te-toggle-btn\').forEach(function (btn) {' . "\n";
echo '                btn.addEventListener(\'click\', function () {' . "\n";
echo '                    var r = parseInt(btn.dataset.row, 10);' . "\n";
echo '                    var c = parseInt(btn.dataset.col, 10);' . "\n";
echo '                    tbl.rows[r][c].e = !tbl.rows[r][c].e;' . "\n";
echo '                    renderGrid(questionItem);' . "\n";
echo '                });' . "\n";
echo '            });' . "\n";
echo '            // Delete row' . "\n";
echo '            teWrap.querySelectorAll(\'.sw-te-del-row-btn\').forEach(function (btn) {' . "\n";
echo '                btn.addEventListener(\'click\', function () {' . "\n";
echo '                    tbl.rows.splice(parseInt(btn.dataset.row, 10), 1);' . "\n";
echo '                    renderGrid(questionItem);' . "\n";
echo '                });' . "\n";
echo '            });' . "\n";
echo '        }' . "\n";
echo '        function initTableEditor(questionItem) {' . "\n";
echo '            var teWrap = questionItem.querySelector(\'.sw-te-wrap\');' . "\n";
echo '            if (!teWrap) { return; }' . "\n";
echo '            // Try to load existing JSON from model_answer textarea.' . "\n";
echo '            var modelInput = questionItem.querySelector(\'.sw-q-model-input\');' . "\n";
echo '            var tbl = null;' . "\n";
echo '            if (modelInput && modelInput.value) {' . "\n";
echo '                try {' . "\n";
echo '                    var p = JSON.parse(modelInput.value);' . "\n";
echo '                    if (p && p.sw_table) { tbl = p; }' . "\n";
echo '                } catch(e) {}' . "\n";
echo '            }' . "\n";
echo '            if (!tbl) { tbl = newTable(3, 4); }' . "\n";
echo '            teWrap._swTable = tbl;' . "\n";
echo '            renderGrid(questionItem);' . "\n";
echo '            // Colour picker live-update' . "\n";
echo '            var colorInp = questionItem.querySelector(\'.sw-te-hdr-color\');' . "\n";
echo '            if (colorInp) {' . "\n";
echo '                colorInp.value = tbl.header_bg || DEFAULT_HDR_BG;' . "\n";
echo '                colorInp.addEventListener(\'input\', function () {' . "\n";
echo '                    tbl.header_bg = colorInp.value;' . "\n";
echo '                    teWrap.querySelectorAll(\'.sw-te-th, .sw-te-corner\').forEach(function (el) {' . "\n";
echo '                        el.style.background = colorInp.value;' . "\n";
echo '                    });' . "\n";
echo '                });' . "\n";
echo '            }' . "\n";
echo '            // Control buttons (add/del row/col)' . "\n";
echo '            var controls = questionItem.querySelector(\'.sw-te-controls\');' . "\n";
echo '            if (controls) {' . "\n";
echo '                controls.addEventListener(\'click\', function (e) {' . "\n";
echo '                    var btn = e.target.closest(\'[data-action]\');' . "\n";
echo '                    if (!btn) { return; }' . "\n";
echo '                    var action = btn.dataset.action;' . "\n";
echo '                    if (action === \'add-row\') {' . "\n";
echo '                        tbl.rows.push(tbl.headers.map(function (_, ci) { return {v: \'\', e: ci > 0}; }));' . "\n";
echo '                        renderGrid(questionItem);' . "\n";
echo '                    } else if (action === \'del-row\') {' . "\n";
echo '                        if (tbl.rows.length > 1) { tbl.rows.pop(); renderGrid(questionItem); }' . "\n";
echo '                    } else if (action === \'add-col\') {' . "\n";
echo '                        tbl.headers.push(\'Column \' + (tbl.headers.length + 1));' . "\n";
echo '                        tbl.rows.forEach(function (row) { row.push({v: \'\', e: true}); });' . "\n";
echo '                        renderGrid(questionItem);' . "\n";
echo '                    } else if (action === \'del-col\') {' . "\n";
echo '                        if (tbl.headers.length > 1) {' . "\n";
echo '                            tbl.headers.pop();' . "\n";
echo '                            tbl.rows.forEach(function (row) { row.pop(); });' . "\n";
echo '                            renderGrid(questionItem);' . "\n";
echo '                        }' . "\n";
echo '                    }' . "\n";
echo '                });' . "\n";
echo '            }' . "\n";
echo '        }' . "\n";
echo '        function serializeTableEditor(questionItem) {' . "\n";
echo '            var teWrap = questionItem.querySelector(\'.sw-te-wrap\');' . "\n";
echo '            if (!teWrap || !teWrap._swTable) { return null; }' . "\n";
echo '            return JSON.stringify(teWrap._swTable);' . "\n";
echo '        }' . "\n";
echo '        // Expose serializer for the save-questions handler.' . "\n";
echo '        window._swSerializeTable = serializeTableEditor;' . "\n";
echo '        // Show/hide table builder / image zone / video zone based on qtype.' . "\n";
echo '        function applyQtype(questionItem, qtype) {' . "\n";
echo '            var plainLbl  = questionItem.querySelector(\'.sw-model-plain-lbl\');' . "\n";
echo '            var tableLbl  = questionItem.querySelector(\'.sw-model-table-lbl\');' . "\n";
echo '            var plainTa   = questionItem.querySelector(\'.sw-q-model-input\');' . "\n";
echo '            var teWrap    = questionItem.querySelector(\'.sw-te-wrap\');' . "\n";
echo '            var teCtrls   = questionItem.querySelector(\'.sw-te-controls\');' . "\n";
echo '            var teHint    = questionItem.querySelector(\'.sw-te-hint\');' . "\n";
echo '            var rteEditor = questionItem.querySelector(\'.sw-q-rte-editor\');' . "\n";
echo '            var rteWrap   = questionItem.querySelector(\'.sw-q-rte-wrap\');' . "\n";
echo '            var imgZone   = questionItem.querySelector(\'.sw-img-zone\');' . "\n";
echo '            var vidZone   = questionItem.querySelector(\'.sw-video-zone\');' . "\n";
echo '            var subGrid   = questionItem.querySelector(\'.sw-q-sub-grid\');' . "\n";
echo '            var isTable   = (qtype === \'table\');' . "\n";
echo '            var isImage   = (qtype === \'image\');' . "\n";
echo '            var isVideo   = (qtype === \'video\');' . "\n";
echo '            var isDisplay = isImage || isVideo;' . "\n";
echo '            // RTE / question text: hide for image/video (content is managed via their zones)' . "\n";
echo '            if (rteEditor) { rteEditor.style.display = isDisplay ? \'none\' : \'\'; }' . "\n";
echo '            // Model answer / rubric sub-grid: hide for image/video (display-only blocks)' . "\n";
echo '            if (subGrid)   { subGrid.style.display   = isDisplay ? \'none\' : \'\'; }' . "\n";
echo '            // Image zone' . "\n";
echo '            if (imgZone)   { imgZone.style.display   = isImage ? \'\' : \'none\'; }' . "\n";
echo '            // Video zone' . "\n";
echo '            if (vidZone)   { vidZone.style.display   = isVideo ? \'\' : \'none\'; }' . "\n";
echo '            // Table builder show/hide' . "\n";
echo '            if (!isDisplay) {' . "\n";
echo '                if (plainLbl)  { plainLbl.style.display  = isTable ? \'none\' : \'\'; }' . "\n";
echo '                if (tableLbl)  { tableLbl.style.display  = isTable ? \'\' : \'none\'; }' . "\n";
echo '                if (plainTa)   { plainTa.style.display   = isTable ? \'none\' : \'\'; }' . "\n";
echo '                if (teWrap)    { teWrap.style.display     = isTable ? \'\' : \'none\'; }' . "\n";
echo '                if (teCtrls)   { teCtrls.style.display    = isTable ? \'\' : \'none\'; }' . "\n";
echo '                if (teHint)    { teHint.style.display     = isTable ? \'\' : \'none\'; }' . "\n";
echo '            }' . "\n";
echo '            if (isTable && teWrap && !teWrap._swTable) {' . "\n";
echo '                initTableEditor(questionItem);' . "\n";
echo '            }' . "\n";
echo '            if (!isTable && plainTa) {' . "\n";
echo '                try {' . "\n";
echo '                    if (JSON.parse(plainTa.value) && JSON.parse(plainTa.value).sw_table) {' . "\n";
echo '                        plainTa.value = \'\';' . "\n";
echo '                    }' . "\n";
echo '                } catch(e) {}' . "\n";
echo '            }' . "\n";
echo '        }' . "\n";
echo '        // Init existing table-type questions on page load.' . "\n";
echo '        document.querySelectorAll(\'#sw-q-list .sw-q-item\').forEach(function (item) {' . "\n";
echo '            var typeSelect = item.querySelector(\'.sw-q-type-select\');' . "\n";
echo '            if (typeSelect && typeSelect.value === \'table\') {' . "\n";
echo '                initTableEditor(item);' . "\n";
echo '            }' . "\n";
echo '        });' . "\n";
echo '        // Listen for qtype dropdown changes.' . "\n";
echo '        var qList = document.getElementById(\'sw-q-list\');' . "\n";
echo '        if (qList) {' . "\n";
echo '            qList.addEventListener(\'change\', function (e) {' . "\n";
echo '                if (!e.target.classList.contains(\'sw-q-type-select\')) { return; }' . "\n";
echo '                var item = e.target.closest(\'.sw-q-item\');' . "\n";
echo '                if (item) { applyQtype(item, e.target.value); }' . "\n";
echo '            });' . "\n";
echo '        }' . "\n";
echo '    })();' . "\n";
echo '    // ---- Publish / unpublish ----' . "\n";
echo '    var publishBtn   = document.getElementById(\'sw-publish-btn\');' . "\n";
echo '    var unpublishBtn = document.getElementById(\'sw-unpublish-btn\');' . "\n";
echo '    if (publishBtn) {' . "\n";
echo '        publishBtn.addEventListener(\'click\', function () {' . "\n";
echo '            if (!confirm(\'Publish this workbook? Students will be able to access and submit answers.\')) return;' . "\n";
echo '            publishBtn.disabled = true;' . "\n";
echo '            ajax({action:\'set_status\', cmid:CMID, status:\'published\'}, function (data) {' . "\n";
echo '                if (data.success) {' . "\n";
echo '                    window.location.reload();' . "\n";
echo '                } else {' . "\n";
echo '                    publishBtn.disabled = false;' . "\n";
echo '                    alert(\'Error: \' + (data.error || \'Could not publish.\'));' . "\n";
echo '                }' . "\n";
echo '            });' . "\n";
echo '        });' . "\n";
echo '    }' . "\n";
echo '    if (unpublishBtn) {' . "\n";
echo '        unpublishBtn.addEventListener(\'click\', function () {' . "\n";
echo '            if (!confirm(\'Unpublish? Students will no longer be able to access this workbook.\')) return;' . "\n";
echo '            unpublishBtn.disabled = true;' . "\n";
echo '            ajax({action:\'set_status\', cmid:CMID, status:\'ready\'}, function (data) {' . "\n";
echo '                if (data.success) {' . "\n";
echo '                    window.location.reload();' . "\n";
echo '                } else {' . "\n";
echo '                    unpublishBtn.disabled = false;' . "\n";
echo '                    alert(\'Error: \' + (data.error || \'Could not unpublish.\'));' . "\n";
echo '                }' . "\n";
echo '            });' . "\n";
echo '        });' . "\n";
echo '    }' . "\n";
echo '    // ---- AI mark all ----' . "\n";
echo '    var aiMarkAllBtn = document.getElementById(\'sw-ai-mark-all-btn\');' . "\n";
echo '    if (aiMarkAllBtn) {' . "\n";
echo '        aiMarkAllBtn.addEventListener(\'click\', function () {' . "\n";
echo '            ajax({action:\'get_submissions\', cmid:CMID}, function (data) {' . "\n";
echo '                if (!data.success) return;' . "\n";
echo '                var submitted = data.submissions.filter(function (s){ return s.status === \'submitted\'; });' . "\n";
echo '                if (submitted.length === 0) { alert(\'No submitted workbooks to mark.\'); return; }' . "\n";
echo '                if (!confirm(OWN_AI ? OWN_AI_STR.markall.replace(\'{$a}\', submitted.length)' . "\n";
echo '                    : \'AI mark \' + submitted.length + \' submissions? This uses \' + (submitted.length' .
    ' * 5) + \' credits.\')) return;' . "\n";
echo '                aiMarkAllBtn.disabled = true;' . "\n";
echo '                aiMarkAllBtn.innerHTML = \'<span class="sw-spinner"></span> Marking...\';' . "\n";
echo '                var done = 0;' . "\n";
echo '                function markNext(i) {' . "\n";
echo '                    if (i >= submitted.length) {' . "\n";
echo '                        aiMarkAllBtn.disabled = false;' . "\n";
echo '                        aiMarkAllBtn.innerHTML = \'AI Mark All Submitted<small' .
    ' style="display:block;font-size:0.7rem;font-weight:normal;">\'' . "\n";
echo '                            + (OWN_AI ? swEsc(OWN_AI_STR.each) : \'(5 credits each)\') + \'</small>\';' . "\n";
echo '                        loadSubmissions();' . "\n";
echo '                        return;' . "\n";
echo '                    }' . "\n";
echo '                    ajax({action:\'ai_mark\', cmid:CMID, submissionid:submitted[i].id}, function () {' . "\n";
echo '                        done++;' . "\n";
echo '                        aiMarkAllBtn.innerHTML = \'<span class="sw-spinner"></span> Marked \' + done +' .
    ' \'/\' + submitted.length;' . "\n";
echo '                        markNext(i + 1);' . "\n";
echo '                    });' . "\n";
echo '                }' . "\n";
echo '                markNext(0);' . "\n";
echo '            });' . "\n";
echo '        });' . "\n";
echo '    }' . "\n";
echo '    // ---- AI mark one ----' . "\n";
echo '    function aiMarkOne(sid, btn) {' . "\n";
echo '        if (!confirm(OWN_AI ? OWN_AI_STR.mark : \'AI mark this submission? This uses 5 credits.\')) return;' . "\n";
echo '        var orig = btn.innerHTML;' . "\n";
echo '        btn.disabled = true;' . "\n";
echo '        btn.innerHTML = \'<span class="sw-spinner"></span>\';' . "\n";
echo '        ajax({action:\'ai_mark\', cmid:CMID, submissionid:sid}, function (data) {' . "\n";
echo '            btn.disabled = false;' . "\n";
echo '            btn.innerHTML = orig;' . "\n";
echo '            if (data.success) {' . "\n";
echo '                loadSubmissions();' . "\n";
echo '            } else {' . "\n";
echo '                alert(\'Marking error: \' + (data.error || \'Unknown\'));' . "\n";
echo '            }' . "\n";
echo '        });' . "\n";
echo '    }' . "\n";
echo '    // ---- Release one ----' . "\n";
echo '    function releaseOne(sid, btn) {' . "\n";
echo '        if (!confirm(\'Release grades to this student? They will see their marks and feedback.\')) return;' . "\n";
echo '        btn.disabled = true;' . "\n";
echo '        ajax({action:\'release_grades\', cmid:CMID, submissionid:sid}, function (data) {' . "\n";
echo '            btn.disabled = false;' . "\n";
echo '            if (data.success) {' . "\n";
echo '                loadSubmissions();' . "\n";
echo '            } else {' . "\n";
echo '                alert(\'Error: \' + (data.error || \'Could not release.\'));' . "\n";
echo '            }' . "\n";
echo '        });' . "\n";
echo '    }' . "\n";
echo '    // ---- Marking console ----' . "\n";
echo '    var overlay       = document.getElementById(\'sw-console-overlay\');' . "\n";
echo '    var closeBtn      = document.getElementById(\'sw-console-close\');' . "\n";
echo '    var studentName   = document.getElementById(\'sw-console-student-name\');' . "\n";
echo '    var totalsDisplay = document.getElementById(\'sw-totals-display\');' . "\n";
echo '    var qContainer    = document.getElementById(\'sw-console-questions\');' . "\n";
echo '    var aiMarkConsBtn = document.getElementById(\'sw-console-ai-mark-btn\');' . "\n";
echo '    var releaseBtn    = document.getElementById(\'sw-console-release-btn\');' . "\n";
echo '    var currentSid    = null;' . "\n";
echo '    closeBtn.addEventListener(\'click\', function () {' . "\n";
echo '        overlay.style.display = \'none\';' . "\n";
echo '        loadSubmissions();' . "\n";
echo '    });' . "\n";
echo '    overlay.addEventListener(\'click\', function (e) {' . "\n";
echo '        if (e.target === overlay) { overlay.style.display = \'none\'; loadSubmissions(); }' . "\n";
echo '    });' . "\n";
echo '    function openConsole(sid, name) {' . "\n";
echo '        currentSid = sid;' . "\n";
echo '        studentName.textContent = \'Student: \' + name;' . "\n";
echo '        overlay.style.display = \'block\';' . "\n";
echo '        qContainer.innerHTML = \'<div style="text-align:center;padding:30px;color:#9ca3af;">Loading...</div>\';' . "\n";
echo '        ajax({action:\'get_marks\', cmid:CMID, submissionid:sid}, function (data) {' . "\n";
echo '            if (!data.success) {' . "\n";
echo '                qContainer.innerHTML = \'<div style="color:#ef4444;padding:20px;">Failed to load: \' +' .
    ' swEsc(data.error||\'unknown\') + \'</div>\';' . "\n";
echo '                return;' . "\n";
echo '            }' . "\n";
echo '            var earned = parseFloat(data.submission.total_marks || 0).toFixed(1);' . "\n";
echo '            var max    = parseFloat(data.submission.max_marks || 0).toFixed(1);' . "\n";
echo '            totalsDisplay.textContent = earned + \' / \' + max;' . "\n";
echo '            var pctEl = document.getElementById(\'sw-totals-pct\');' . "\n";
echo '            if (pctEl && max > 0) {' . "\n";
echo '                pctEl.textContent = Math.round((earned / max) * 100) + \'%\';' . "\n";
echo '            }' . "\n";
echo '            var html = \'\';' . "\n";
echo '            data.questions.forEach(function (q) {' . "\n";
echo '                if (q.qtype === \'heading\') return;' . "\n";
echo '                var aiMark = q.ai_mark !== null ? q.ai_mark : \'\';' . "\n";
echo '                var tMark  = q.teacher_mark !== null ? q.teacher_mark : (aiMark !== \'\' ? aiMark : \'\');' . "\n";
echo '                var comment = q.teacher_comment || q.ai_comment || \'\';' . "\n";
echo '                var confClass = q.ai_confidence ? \'sw-ai-conf-\' + q.ai_confidence : \'\';' . "\n";
echo '                html += \'<div class="sw-mark-question" data-qid="\' + q.id + \'">\';' . "\n";
echo '                html += \'  <div class="sw-mark-q-header">\';' . "\n";
echo '                html += \'    <div class="sw-mark-q-text">\' + (q.label ? \'<strong>\' + swEsc(q.label) +' .
    ' \'</strong> &mdash; \' : \'\') + q.questiontext + \'</div>\';' . "\n";
echo '                html += \'    <div class="sw-mark-q-maxmarks">/ \' + q.marks + \' marks</div>\';' . "\n";
echo '                html += \'  </div>\';' . "\n";
echo '                html += \'  <div class="sw-mark-answer-block"><div class="sw-mark-answer-label">Student' .
    ' answer</div>\' + (q.student_answer ? swEscMultiline(q.student_answer) : \'<em' .
    ' style="color:#94a3b8">No answer provided</em>\') + \'</div>\';' . "\n";
echo '                if (q.model_answer) {' . "\n";
echo '                    html += \'  <div class="sw-mark-answer-block sw-mark-answer-block-model"><div' .
    ' class="sw-mark-answer-label sw-mark-answer-label-model">Model answer</div>\' +' .
    ' String(q.model_answer == null ? \'\' :' .
    ' ' .
        'q.model_answer).replace(/&/g,\'&amp;\').replace(/</g,\'&lt;\').replace(/>/g,\'&gt;' .
            '\').replace(/"/g,\'&quot;\').replace(/\\n/g, ' .
        '\'<br>\') + \'</div>\';' . "\n";
echo '                }' . "\n";
echo '                if (aiMark !== \'\') {' . "\n";
echo '                    var confBadge = q.ai_confidence ? \'<span class="sw-ai-confidence \' + confClass +' .
    ' \'">\' + swEsc(q.ai_confidence) + \'</span>\' : \'\';' . "\n";
echo '                    html += \'  <div class="sw-ai-suggestion"><div class="sw-ai-suggestion-label">AI' .
    ' Suggestion</div>\';' . "\n";
echo '                    html += \'  <span class="sw-ai-mark-val">\' + aiMark + \' / \' + q.marks +' .
    ' \'</span>\' + confBadge;' . "\n";
echo '                    if (q.ai_comment) html += \'  <div' .
    ' style="font-size:0.84rem;color:#6b7280;margin-top:6px;line-height:1.5;">\' +' .
    ' swEscMultiline(q.ai_comment) + \'</div>\';' . "\n";
echo '                    html += \'  </div>\';' . "\n";
echo '                }' . "\n";
echo '                html += \'  <div class="sw-mark-controls">\';' . "\n";
echo '                html += \'    <span class="sw-mark-controls-label">Mark</span>\';' . "\n";
echo '                html += \'    <input type="number" class="sw-mark-input" data-qid="\' + q.id + \'"' .
    ' value="\' + tMark + \'" min="0" max="\' + q.marks + \'" step="0.5" placeholder="0">\';' . "\n";
echo '                html += \'    <textarea class="sw-comment-input" rows="2" data-qid="\' + q.id + \'"' .
    ' placeholder="Add feedback comment...">\' + swEsc(comment) + \'</textarea>\';' . "\n";
echo '                html += \'    <select class="sw-mark-status-select sw-mark-status" data-qid="\' + q.id + \'">\';' . "\n";
echo '                html += \'      <option value="approved"\'  + (q.mark_status===\'approved\'  ?\'' .
    ' selected\':\'\') + \'>Approved</option>\';' . "\n";
echo '                html += \'      <option value="overridden"\'+ (q.mark_status===\'overridden\'?\'' .
    ' selected\':\'\') + \'>Override</option>\';' . "\n";
echo '                html += \'      <option value="reanswer"\'  + (q.mark_status===\'reanswer\'  ?\'' .
    ' selected\':\'\') + \'>Needs re-answer</option>\';' . "\n";
echo '                html += \'    </select>\';' . "\n";
echo '                html += \'    <button class="btn btn-sm btn-secondary sw-save-mark-btn" data-qid="\' +' .
    ' q.id + \'">Save</button>\';' . "\n";
echo '                html += \'  </div>\';' . "\n";
echo '                html += \'</div>\';' . "\n";
echo '            });' . "\n";
echo '            qContainer.innerHTML = html || \'<p style="color:#9ca3af;">No markable questions.</p>\';' . "\n";
echo '            // Bind save mark' . "\n";
echo '            qContainer.querySelectorAll(\'.sw-save-mark-btn\').forEach(function (btn) {' . "\n";
echo '                btn.addEventListener(\'click\', function () {' . "\n";
echo '                    var qid     = btn.dataset.qid;' . "\n";
echo '                    var markEl  = qContainer.querySelector(\'.sw-mark-input[data-qid="\' + qid + \'"]\');' . "\n";
echo '                    var commEl  = qContainer.querySelector(\'.sw-comment-input[data-qid="\' + qid + \'"]\');' . "\n";
echo '                    var statEl  = qContainer.querySelector(\'.sw-mark-status[data-qid="\' + qid + \'"]\');' . "\n";
echo '                    var orig = btn.innerHTML;' . "\n";
echo '                    btn.disabled = true;' . "\n";
echo '                    ajax({' . "\n";
echo '                        action: \'save_mark\', cmid: CMID, submissionid: currentSid,' . "\n";
echo '                        questionid: qid, mark: markEl.value,' . "\n";
echo '                        comment: commEl.value, mark_status: statEl.value' . "\n";
echo '                    }, function (data) {' . "\n";
echo '                        btn.disabled = false;' . "\n";
echo '                        if (data.success) {' . "\n";
echo '                            btn.textContent = \'Saved\';' . "\n";
echo '                            totalsDisplay.textContent = parseFloat(data.total_earned).toFixed(1) + \' /' .
    ' \' + parseFloat(data.total_max).toFixed(1);' . "\n";
echo '                            setTimeout(function (){ btn.innerHTML = orig; }, 1500);' . "\n";
echo '                        } else {' . "\n";
echo '                            btn.innerHTML = orig;' . "\n";
echo '                            alert(\'Save failed: \' + (data.error||\'unknown\'));' . "\n";
echo '                        }' . "\n";
echo '                    });' . "\n";
echo '                });' . "\n";
echo '            });' . "\n";
echo '        });' . "\n";
echo '    }' . "\n";
echo '    // Console: request re-answer' . "\n";
echo '    var resetBtn = document.getElementById(\'sw-console-reset-btn\');' . "\n";
echo '    if (resetBtn) {' . "\n";
echo '        resetBtn.addEventListener(\'click\', function () {' . "\n";
echo '            if (!currentSid) return;' . "\n";
echo '            if (!confirm(\'Send this workbook back to the student for re-answering?\\n\\nOnly questions' .
    ' you flagged as "Needs re-answer" will be unlocked. The student will be notified and must' .
    ' resubmit.\')) return;' . "\n";
echo '            resetBtn.disabled = true;' . "\n";
echo '            ajax({action:\'reset_submission\', cmid:CMID, submissionid:currentSid}, function (data) {' . "\n";
echo '                resetBtn.disabled = false;' . "\n";
echo '                if (data.success) {' . "\n";
echo '                    overlay.style.display = \'none\';' . "\n";
echo '                    loadSubmissions();' . "\n";
echo '                    alert(\'Done — \' + data.flagged + \' question(s) sent back for re-answer. The' .
    ' student can now edit and resubmit.\');' . "\n";
echo '                } else {' . "\n";
echo '                    alert(\'Could not reset: \' + (data.error || \'Unknown error.\'));' . "\n";
echo '                }' . "\n";
echo '            });' . "\n";
echo '        });' . "\n";
echo '    }' . "\n";
echo '    // Console: AI mark this' . "\n";
echo '    if (aiMarkConsBtn) {' . "\n";
echo '        aiMarkConsBtn.addEventListener(\'click\', function () {' . "\n";
echo '            if (!currentSid) return;' . "\n";
echo '            if (!confirm(OWN_AI ? OWN_AI_STR.mark : \'AI mark this submission? 5 credits will be' .
    ' deducted.\')) return;' . "\n";
echo '            aiMarkConsBtn.disabled = true;' . "\n";
echo '            aiMarkConsBtn.innerHTML = \'<span class="sw-spinner sw-spinner-dark"></span> Marking...\';' . "\n";
echo '            ajax({action:\'ai_mark\', cmid:CMID, submissionid:currentSid}, function (data) {' . "\n";
echo '                aiMarkConsBtn.disabled = false;' . "\n";
echo '                aiMarkConsBtn.textContent = \'AI Mark This\';' . "\n";
echo '                if (data.success) {' . "\n";
echo '                    openConsole(currentSid, studentName.textContent.replace(\'Student: \',\'\'));' . "\n";
echo '                } else {' . "\n";
echo '                    alert(\'Marking error: \' + (data.error||\'Unknown\'));' . "\n";
echo '                }' . "\n";
echo '            });' . "\n";
echo '        });' . "\n";
echo '    }' . "\n";
echo '    // Console: release' . "\n";
echo '    if (releaseBtn) {' . "\n";
echo '        releaseBtn.addEventListener(\'click\', function () {' . "\n";
echo '            if (!currentSid) return;' . "\n";
echo '            if (!confirm(\'Release grades to this student? They will see marks and comments.\')) return;' . "\n";
echo '            releaseBtn.disabled = true;' . "\n";
echo '            ajax({action:\'release_grades\', cmid:CMID, submissionid:currentSid}, function (data) {' . "\n";
echo '                releaseBtn.disabled = false;' . "\n";
echo '                if (data.success) {' . "\n";
echo '                    overlay.style.display = \'none\';' . "\n";
echo '                    loadSubmissions();' . "\n";
echo '                    alert(\'Grades released successfully.\');' . "\n";
echo '                } else {' . "\n";
echo '                    alert(\'Error: \' + (data.error||\'Could not release.\'));' . "\n";
echo '                }' . "\n";
echo '            });' . "\n";
echo '        });' . "\n";
echo '    }' . "\n";
echo '    // ---- Workbook settings card ----' . "\n";
echo '    var studentNameToggle = document.getElementById(\'sw-setting-studentname\');' . "\n";
echo '    var groupMembersSelect = document.getElementById(\'sw-setting-groupmembers\');' . "\n";
echo '    var settingsSaved = document.getElementById(\'sw-settings-saved\');' . "\n";
echo '    var manualGradingToggle = document.getElementById(\'sw-setting-manualgrading\');' . "\n";
echo '    function saveSettings() {' . "\n";
echo '        if (settingsSaved) { settingsSaved.style.display = \'none\'; }' . "\n";
echo '        ajax({' . "\n";
echo '            action:          \'save_settings\',' . "\n";
echo '            cmid:            CMID,' . "\n";
echo '            showstudentname: (studentNameToggle && studentNameToggle.checked) ? 1 : 0,' . "\n";
echo '            numgroupmembers: groupMembersSelect ? parseInt(groupMembersSelect.value, 10) : 0,' . "\n";
echo '            manualgrading:   (PLATFORM_MG_ALLOWED && manualGradingToggle && manualGradingToggle.checked) ? 1 : 0' . "\n";
echo '        }, function (data) {' . "\n";
echo '            if (data.success && settingsSaved) {' . "\n";
echo '                settingsSaved.style.display = \'inline\';' . "\n";
echo '                setTimeout(function (){ settingsSaved.style.display = \'none\'; }, 2000);' . "\n";
echo '                // Reflect mode change immediately without full page reload' . "\n";
echo '                if (typeof data.manual_grading !== \'undefined\') {' . "\n";
echo '                    MANUAL_GRADING = (data.manual_grading == 1);' . "\n";
echo '                    loadSubmissions();' . "\n";
echo '                }' . "\n";
echo '            }' . "\n";
echo '        });' . "\n";
echo '    }' . "\n";
echo '    function syncPreviewToSettings() {' . "\n";
echo '        var pvSname  = document.getElementById(\'sw-pv-studentname-block\');' . "\n";
echo '        var pvGmBlock = document.getElementById(\'sw-pv-groupmembers-block\');' . "\n";
echo '        var numGm = groupMembersSelect ? parseInt(groupMembersSelect.value, 10) : 0;' . "\n";
echo '        if (pvSname) {' . "\n";
echo '            pvSname.style.display = (studentNameToggle && studentNameToggle.checked) ? \'\' : \'none\';' . "\n";
echo '        }' . "\n";
echo '        if (pvGmBlock) {' . "\n";
echo '            pvGmBlock.style.display = numGm > 0 ? \'\' : \'none\';' . "\n";
echo '            for (var gmi = 1; gmi <= 6; gmi++) {' . "\n";
echo '                var gmRow = document.getElementById(\'sw-pv-gm-row-\' + gmi);' . "\n";
echo '                if (gmRow) { gmRow.style.display = gmi <= numGm ? \'\' : \'none\'; }' . "\n";
echo '            }' . "\n";
echo '        }' . "\n";
echo '    }' . "\n";
echo '    if (studentNameToggle) {' . "\n";
echo '        studentNameToggle.addEventListener(\'change\', function () { syncPreviewToSettings(); saveSettings(); });' . "\n";
echo '    }' . "\n";
echo '    if (groupMembersSelect) {' . "\n";
echo '        groupMembersSelect.addEventListener(\'change\', function () { syncPreviewToSettings(); saveSettings(); });' . "\n";
echo '    }' . "\n";
echo '    if (manualGradingToggle) {' . "\n";
echo '        manualGradingToggle.addEventListener(\'change\', function () { saveSettings(); });' . "\n";
echo '    }' . "\n";
echo '    // ---- Manual grading console ----' . "\n";
echo '    var manualOverlay    = document.getElementById(\'sw-manual-overlay\');' . "\n";
echo '    var manualClose      = document.getElementById(\'sw-manual-close\');' . "\n";
echo '    var manualStudentName = document.getElementById(\'sw-manual-student-name\');' . "\n";
echo '    var manualQContainer = document.getElementById(\'sw-manual-questions\');' . "\n";
echo '    var manualTotalsDisplay = document.getElementById(\'sw-manual-totals-display\');' . "\n";
echo '    var manualTotalsPct  = document.getElementById(\'sw-manual-totals-pct\');' . "\n";
echo '    var manualSaveBtn    = document.getElementById(\'sw-manual-save-btn\');' . "\n";
echo '    var manualCurrentSid = null;' . "\n";
echo '    var manualMaxMap     = {};' . "\n";
echo '    if (manualClose) {' . "\n";
echo '        manualClose.addEventListener(\'click\', function () {' . "\n";
echo '            manualOverlay.style.display = \'none\';' . "\n";
echo '            loadSubmissions();' . "\n";
echo '        });' . "\n";
echo '    }' . "\n";
echo '    if (manualOverlay) {' . "\n";
echo '        manualOverlay.addEventListener(\'click\', function (e) {' . "\n";
echo '            if (e.target === manualOverlay) { manualOverlay.style.display = \'none\'; loadSubmissions(); }' . "\n";
echo '        });' . "\n";
echo '    }' . "\n";
echo '    function manualRecalcTotal() {' . "\n";
echo '        var total = 0;' . "\n";
echo '        var max   = 0;' . "\n";
echo '        manualQContainer.querySelectorAll(\'.sw-checklist-mark-input\').forEach(function (inp) {' . "\n";
echo '            var qid  = inp.dataset.qid;' . "\n";
echo '            var val  = parseFloat(inp.value) || 0;' . "\n";
echo '            total   += val;' . "\n";
echo '            max     += (manualMaxMap[qid] || 0);' . "\n";
echo '        });' . "\n";
echo '        if (manualTotalsDisplay) manualTotalsDisplay.textContent = total.toFixed(1) + \' / \' + max.toFixed(1);' . "\n";
echo '        if (manualTotalsPct)    manualTotalsPct.textContent = max > 0 ? Math.round((total / max) * 100) +' .
    ' \'%\' : \'\';' . "\n";
echo '    }' . "\n";
echo '    function openManualConsole(sid, name) {' . "\n";
echo '        manualCurrentSid = sid;' . "\n";
echo '        manualStudentName.textContent = \'Student: \' + name;' . "\n";
echo '        manualOverlay.style.display = \'block\';' . "\n";
echo '        manualQContainer.innerHTML = \'<div style="text-align:center;padding:30px;color:#9ca3af;">Loading...</div>\';' . "\n";
echo '        ajax({action:\'get_marks\', cmid:CMID, submissionid:sid}, function (data) {' . "\n";
echo '            if (!data.success) {' . "\n";
echo '                manualQContainer.innerHTML = \'<div style="color:#ef4444;padding:20px;">Failed to load:' .
    ' \' + swEsc(data.error||\'unknown\') + \'</div>\';' . "\n";
echo '                return;' . "\n";
echo '            }' . "\n";
echo '            manualMaxMap = {};' . "\n";
echo '            var html = \'\';' . "\n";
echo '            data.questions.forEach(function (q) {' . "\n";
echo '                if (q.qtype === \'heading\' || q.qtype === \'dochtml\') return;' . "\n";
echo '                manualMaxMap[q.id] = q.marks;' . "\n";
echo '                var tMark = q.teacher_mark !== null ? q.teacher_mark : \'\';' . "\n";
echo '                var comment = q.teacher_comment || \'\';' . "\n";
echo '                var isFullMarks = (tMark !== \'\' && parseFloat(tMark) >= parseFloat(q.marks));' . "\n";
echo '                html += \'<div class="sw-checklist-row" data-qid="\' + q.id + \'">\';' . "\n";
echo '                // Question header' . "\n";
echo '                html += \'<div class="sw-checklist-q-header">\';' . "\n";
echo '                html += \'  <div class="sw-checklist-q-text">\' + (q.label ? \'<strong>\' +' .
    ' swEsc(q.label) + \'</strong> &mdash; \' : \'\') + q.questiontext + \'</div>\';' . "\n";
echo '                html += \'  <div class="sw-checklist-q-max">/ \' + q.marks + \'</div>\';' . "\n";
echo '                html += \'</div>\';' . "\n";
echo '                // Student answer' . "\n";
echo '                if (q.student_answer) {' . "\n";
echo '                    html += \'<div class="sw-checklist-answer">\';' . "\n";
echo '                    html += \'  <div class="sw-checklist-answer-label">Student answer</div>\';' . "\n";
echo '                    html += \'  <div class="sw-checklist-answer-text">\' +' .
    ' swEscMultiline(q.student_answer) + \'</div>\';' . "\n";
echo '                    html += \'</div>\';' . "\n";
echo '                } else {' . "\n";
echo '                    html += \'<div class="sw-checklist-answer sw-checklist-answer-empty"><em>No answer' .
    ' provided</em></div>\';' . "\n";
echo '                }' . "\n";
echo '                // Mark controls' . "\n";
echo '                html += \'<div class="sw-checklist-mark-row">\';' . "\n";
echo '                html += \'  <label class="sw-checklist-full-label">\';' . "\n";
echo '                html += \'    <input type="checkbox" class="sw-checklist-full-cb" data-qid="\' + q.id +' .
    ' \'" data-max="\' + q.marks + \'"\' + (isFullMarks ? \' checked\' : \'\') + \'>\';' . "\n";
echo '                html += \'    Full marks (\' + q.marks + \')\';' . "\n";
echo '                html += \'  </label>\';' . "\n";
echo '                html += \'  <div class="sw-checklist-partial">\';' . "\n";
echo '                html += \'    <span class="sw-checklist-partial-label">Awarded</span>\';' . "\n";
echo '                html += \'    <input type="number" class="sw-checklist-mark-input" data-qid="\' + q.id +' .
    ' \'" value="\' + (tMark !== \'\' ? parseFloat(tMark).toFixed(1) : \'0.0\') + \'" min="0"' .
    ' max="\' + q.marks + \'" step="0.5"\' + (isFullMarks ? \' disabled\' : \'\') + \'>\';' . "\n";
echo '                html += \'  </div>\';' . "\n";
echo '                html += \'</div>\';' . "\n";
echo '                // Comment' . "\n";
echo '                html += \'<textarea class="sw-checklist-comment" data-qid="\' + q.id + \'" rows="2"' .
    ' placeholder="Optional feedback comment...">\' + swEsc(comment) + \'</textarea>\';' . "\n";
echo '                html += \'</div>\';' . "\n";
echo '            });' . "\n";
echo '            manualQContainer.innerHTML = html || \'<p style="color:#9ca3af;padding:20px;">No markable' .
    ' questions found.</p>\';' . "\n";
echo '            // Bind full-marks checkbox' . "\n";
echo '            manualQContainer.querySelectorAll(\'.sw-checklist-full-cb\').forEach(function (cb) {' . "\n";
echo '                cb.addEventListener(\'change\', function () {' . "\n";
echo '                    var qid    = cb.dataset.qid;' . "\n";
echo '                    var maxVal = parseFloat(cb.dataset.max) || 0;' . "\n";
echo '                    var markInp = manualQContainer.querySelector(\'.sw-checklist-mark-input[data-qid="\'' .
    ' + qid + \'"]\');' . "\n";
echo '                    if (cb.checked) {' . "\n";
echo '                        markInp.value   = maxVal.toFixed(1);' . "\n";
echo '                        markInp.disabled = true;' . "\n";
echo '                    } else {' . "\n";
echo '                        markInp.value   = \'0.0\';' . "\n";
echo '                        markInp.disabled = false;' . "\n";
echo '                        markInp.focus();' . "\n";
echo '                    }' . "\n";
echo '                    manualRecalcTotal();' . "\n";
echo '                });' . "\n";
echo '            });' . "\n";
echo '            // Bind mark input live total' . "\n";
echo '            manualQContainer.querySelectorAll(\'.sw-checklist-mark-input\').forEach(function (inp) {' . "\n";
echo '                inp.addEventListener(\'input\', function () { manualRecalcTotal(); });' . "\n";
echo '            });' . "\n";
echo '            manualRecalcTotal();' . "\n";
echo '        });' . "\n";
echo '    }' . "\n";
echo '    if (manualSaveBtn) {' . "\n";
echo '        manualSaveBtn.addEventListener(\'click\', function () {' . "\n";
echo '            if (!manualCurrentSid) return;' . "\n";
echo '            var marks = [];' . "\n";
echo '            manualQContainer.querySelectorAll(\'.sw-checklist-row\').forEach(function (row) {' . "\n";
echo '                var qid     = row.dataset.qid;' . "\n";
echo '                var markInp = row.querySelector(\'.sw-checklist-mark-input\');' . "\n";
echo '                var commentEl = row.querySelector(\'.sw-checklist-comment\');' . "\n";
echo '                if (!markInp) return;' . "\n";
echo '                marks.push({' . "\n";
echo '                    questionid: parseInt(qid, 10),' . "\n";
echo '                    mark:       parseFloat(markInp.value) || 0,' . "\n";
echo '                    comment:    commentEl ? commentEl.value : \'\'' . "\n";
echo '                });' . "\n";
echo '            });' . "\n";
echo '            if (marks.length === 0) { alert(\'No questions to grade.\'); return; }' . "\n";
echo '            if (!confirm(\'Save grades and release to student? This will update their Moodle gradebook.\')) return;' . "\n";
echo '            manualSaveBtn.disabled = true;' . "\n";
echo '            manualSaveBtn.innerHTML = \'<span class="sw-spinner"></span> Saving...\';' . "\n";
echo '            ajax({' . "\n";
echo '                action:       \'manual_mark_submission\',' . "\n";
echo '                cmid:         CMID,' . "\n";
echo '                submissionid: manualCurrentSid,' . "\n";
echo '                marks:        JSON.stringify(marks)' . "\n";
echo '            }, function (data) {' . "\n";
echo '                manualSaveBtn.disabled = false;' . "\n";
echo '                manualSaveBtn.innerHTML = \'<svg width="14" height="14" viewBox="0 0 24 24" fill="none"' .
    ' stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"' .
    ' style="display:inline-block;vertical-align:-2px;margin-right:5px;"><polyline points="9 11 12' .
    ' 14 22 4"/><path d="M21 12v7a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h11"/></svg> Save' .
    ' &amp; Release Grades\';' . "\n";
echo '                if (data.success) {' . "\n";
echo '                    manualOverlay.style.display = \'none\';' . "\n";
echo '                    loadSubmissions();' . "\n";
echo '                    alert(\'Grades saved and released to student. Total: \' +' .
    ' parseFloat(data.total_earned).toFixed(1) + \' / \' + parseFloat(data.total_max).toFixed(1));' . "\n";
echo '                } else {' . "\n";
echo '                    alert(\'Error saving grades: \' + (data.error || \'Unknown error.\'));' . "\n";
echo '                }' . "\n";
echo '            });' . "\n";
echo '        });' . "\n";
echo '    }' . "\n";
echo '    // ---- Student preview overlay ----' . "\n";
echo '    var previewOverlay = document.getElementById(\'sw-student-preview-overlay\');' . "\n";
echo '    var viewStudentBtn = document.getElementById(\'sw-view-student-btn\');' . "\n";
echo '    var previewClose   = document.getElementById(\'sw-student-preview-close\');' . "\n";
echo '    if (viewStudentBtn && previewOverlay) {' . "\n";
echo '        viewStudentBtn.addEventListener(\'click\', function () {' . "\n";
echo '            previewOverlay.style.display = \'block\';' . "\n";
echo '            document.body.style.overflow = \'hidden\';' . "\n";
echo '            previewOverlay.scrollTop = 0;' . "\n";
echo '        });' . "\n";
echo '    }' . "\n";
echo '    if (previewClose && previewOverlay) {' . "\n";
echo '        previewClose.addEventListener(\'click\', function () {' . "\n";
echo '            previewOverlay.style.display = \'none\';' . "\n";
echo '            document.body.style.overflow = \'\';' . "\n";
echo '        });' . "\n";
echo '    }' . "\n";
echo '    document.addEventListener(\'keydown\', function (e) {' . "\n";
echo '        if (e.key === \'Escape\' && previewOverlay && previewOverlay.style.display !== \'none\') {' . "\n";
echo '            previewOverlay.style.display = \'none\';' . "\n";
echo '            document.body.style.overflow = \'\';' . "\n";
echo '        }' . "\n";
echo '    });' . "\n";
echo '    // ================================================================' . "\n";
echo '    // DOCUMENT VIEW — tab switching' . "\n";
echo '    // ================================================================' . "\n";
echo '    (function () {' . "\n";
echo '        var tabDv  = document.getElementById(\'sw-tab-dv\');' . "\n";
echo '        var tabQl  = document.getElementById(\'sw-tab-ql\');' . "\n";
echo '        var paneDv = document.getElementById(\'sw-dv-wrap\');' . "\n";
echo '        var paneQl = document.getElementById(\'sw-q-editor-body\');' . "\n";
echo '        if (!tabDv || !tabQl) { return; }' . "\n";
echo '        var LS_KEY = \'sw_view_tab_\' + CMID;' . "\n";
echo '        var active = \'dv\';' . "\n";
echo '        try { var _s = localStorage.getItem(LS_KEY); if (_s === \'ql\') { active = \'ql\'; } } catch(e) {}' . "\n";
echo '        function setTab(tab) {' . "\n";
echo '            active = tab;' . "\n";
echo '            try { localStorage.setItem(LS_KEY, tab); } catch(e) {}' . "\n";
echo '            if (tab === \'dv\') {' . "\n";
echo '                tabDv.classList.add(\'sw-tab-active\');' . "\n";
echo '                tabQl.classList.remove(\'sw-tab-active\');' . "\n";
echo '                if (paneDv) { paneDv.style.display = \'\'; }' . "\n";
echo '                if (paneQl) { paneQl.style.display = \'none\'; }' . "\n";
echo '            } else {' . "\n";
echo '                tabQl.classList.add(\'sw-tab-active\');' . "\n";
echo '                tabDv.classList.remove(\'sw-tab-active\');' . "\n";
echo '                if (paneQl) { paneQl.style.display = \'\'; }' . "\n";
echo '                if (paneDv) { paneDv.style.display = \'none\'; }' . "\n";
echo '            }' . "\n";
echo '        }' . "\n";
echo '        setTab(active);' . "\n";
echo '        tabDv.addEventListener(\'click\', function () { setTab(\'dv\'); });' . "\n";
echo '        tabQl.addEventListener(\'click\', function () { setTab(\'ql\'); });' . "\n";
echo '    })();' . "\n";
echo '    // ================================================================' . "\n";
echo '    // DOCUMENT VIEW — floating edit panel' . "\n";
echo '    // ================================================================' . "\n";
echo '    (function () {' . "\n";
echo '        var fpEl       = document.getElementById(\'sw-fp\');' . "\n";
echo '        var fpBackdrop = document.getElementById(\'sw-fp-backdrop\');' . "\n";
echo '        var fpBadge    = document.getElementById(\'sw-fp-badge\');' . "\n";
echo '        var fpTitle    = document.getElementById(\'sw-fp-title\');' . "\n";
echo '        var fpBody     = document.getElementById(\'sw-fp-body\');' . "\n";
echo '        var fpClose    = document.getElementById(\'sw-fp-close\');' . "\n";
echo '        var fpCancel   = document.getElementById(\'sw-fp-cancel\');' . "\n";
echo '        var fpSaveBtn  = document.getElementById(\'sw-fp-save\');' . "\n";
echo '        var fpDeleteBtn= document.getElementById(\'sw-fp-delete\');' . "\n";
echo '        if (!fpEl) { return; }' . "\n";
echo '        var _curQid  = null;' . "\n";
echo '        var _curItem = null;' . "\n";
echo '        // ---- helpers ----' . "\n";
echo '        function _esc(s)  ' .
    ' { return ' .
        'String(s||\'\').replace(/&/g,\'&amp;\').replace(/</g,\'&lt;\').replace(/>/g,\'&gt;\').replace(/"/g,\'&quot;\'); ' .
        '}' . "\n";
echo '        function _escT(s) ' .
    ' { return String(s||\'\').replace(/&/g,\'&amp;\').replace(/</g,\'&lt;\').replace(/>/g,\'&gt;\'); }' . "\n";
echo '        // ---- open / close ----' . "\n";
echo '        function openPanel(qid, item) {' . "\n";
echo '            _curQid  = qid;' . "\n";
echo '            _curItem = item;' . "\n";
echo '            document.querySelectorAll(\'.sw-dv-item.sw-dv-selected\').forEach(function (el) {' . "\n";
echo '                el.classList.remove(\'sw-dv-selected\');' . "\n";
echo '            });' . "\n";
echo '            item.classList.add(\'sw-dv-selected\');' . "\n";
echo '            var qtype     = item.dataset.qtype;' . "\n";
echo '            var isHeading = (qtype === \'heading\');' . "\n";
echo '            var isDochtml = (qtype === \'dochtml\');' . "\n";
echo '            var isImage   = (qtype === \'image\');' . "\n";
echo '            var isVideo   = (qtype === \'video\');' . "\n";
echo '            if (isHeading) {' . "\n";
echo '                fpBadge.textContent = \'HDG\';' . "\n";
echo '                fpBadge.className   = \'sw-fp-badge sw-fp-badge-heading\';' . "\n";
echo '                fpTitle.textContent = \'Edit Heading\';' . "\n";
echo '            } else if (isDochtml) {' . "\n";
echo '                fpBadge.textContent = \'BLOCK\';' . "\n";
echo '                fpBadge.className   = \'sw-fp-badge sw-fp-badge-dochtml\';' . "\n";
echo '                fpTitle.textContent = \'HTML Display Block\';' . "\n";
echo '            } else if (isImage) {' . "\n";
echo '                fpBadge.textContent = \'IMG\';' . "\n";
echo '                fpBadge.className   = \'sw-fp-badge sw-fp-badge-image\';' . "\n";
echo '                fpTitle.textContent = \'Edit Image\';' . "\n";
echo '            } else if (isVideo) {' . "\n";
echo '                fpBadge.textContent = \'VID\';' . "\n";
echo '                fpBadge.className   = \'sw-fp-badge sw-fp-badge-video\';' . "\n";
echo '                fpTitle.textContent = \'Edit Video\';' . "\n";
echo '            } else {' . "\n";
echo '                var numEl = item.querySelector(\'.sw-dv-q-num\');' . "\n";
echo '                fpBadge.textContent = numEl ? numEl.textContent : \'Q\';' . "\n";
echo '                fpBadge.className   = \'sw-fp-badge sw-fp-badge-question\';' . "\n";
echo '                fpTitle.textContent = \'Edit Question\';' . "\n";
echo '            }' . "\n";
echo '            buildBody(qid, qtype);' . "\n";
echo '            fpEl.style.display = \'-webkit-box\';' . "\n";
echo '            fpEl.style.display = \'-ms-flexbox\';' . "\n";
echo '            fpEl.style.display = \'flex\';' . "\n";
echo '            fpBackdrop.style.display = \'block\';' . "\n";
echo '            document.body.style.overflow = \'hidden\';' . "\n";
echo '        }' . "\n";
echo '        function closePanel() {' . "\n";
echo '            fpEl.style.display = \'none\';' . "\n";
echo '            fpBackdrop.style.display = \'none\';' . "\n";
echo '            document.body.style.overflow = \'\';' . "\n";
echo '            if (_curItem) { _curItem.classList.remove(\'sw-dv-selected\'); }' . "\n";
echo '            _curQid  = null;' . "\n";
echo '            _curItem = null;' . "\n";
echo '        }' . "\n";
echo '        // ---- build panel body ----' . "\n";
echo '        function buildBody(qid, qtype) {' . "\n";
echo '            var isHeading = (qtype === \'heading\');' . "\n";
echo '            var isDochtml = (qtype === \'dochtml\');' . "\n";
echo '            var isImage   = (qtype === \'image\');' . "\n";
echo '            var isVideo   = (qtype === \'video\');' . "\n";
echo '            var isDisplay = isImage || isVideo;' . "\n";
echo '            var cardItem = document.querySelector(\'#sw-q-list .sw-q-item[data-qid="\' + qid + \'"]\');' . "\n";
echo '            var label = \'\', questiontext = \'\', marks = 1, model_answer = \'\', rubric_notes = \'\',' .
    ' vidUrl = \'\', imgData = \'\';' . "\n";
echo '            if (cardItem) {' . "\n";
echo '                var ci_label  = cardItem.querySelector(\'.sw-q-label-input\');' . "\n";
echo '                var ci_text   = cardItem.querySelector(\'.sw-q-text-input\');' . "\n";
echo '                var ci_marks  = cardItem.querySelector(\'.sw-q-item-marks-input\');' . "\n";
echo '                var ci_model  = cardItem.querySelector(\'.sw-q-model-input\');' . "\n";
echo '                var ci_rubric = cardItem.querySelector(\'.sw-q-rubric-input\');' . "\n";
echo '                var ci_type   = cardItem.querySelector(\'.sw-q-type-select\');' . "\n";
echo '                var ci_img    = cardItem.querySelector(\'.sw-img-data-input\');' . "\n";
echo '                var ci_vid    = cardItem.querySelector(\'.sw-video-url-input\');' . "\n";
echo '                if (ci_label)  { label        = ci_label.value; }' . "\n";
echo '                if (ci_text)   { questiontext = ci_text.innerHTML; }' . "\n";
echo '                if (ci_marks)  { marks        = parseFloat(ci_marks.value) || 1; }' . "\n";
echo '                if (ci_model)  { model_answer = ci_model.value; }' . "\n";
echo '                if (ci_rubric) { rubric_notes = ci_rubric.value; }' . "\n";
echo '                if (ci_type)  ' .
    ' { qtype        = ci_type.value; isHeading = (qtype === \'heading\'); isImage = (qtype === ' .
        '\'image\'); isVideo = (qtype === \'video\'); isDisplay = isImage || isVideo; }' . "\n";
echo '                if (ci_img)    { imgData      = ci_img.value; }' . "\n";
echo '                if (ci_vid)    { vidUrl       = ci_vid.value; }' . "\n";
echo '            }' . "\n";
echo '            var h = \'\';' . "\n";
echo '            if (isDochtml) {' . "\n";
echo '                h += \'<div class="sw-fp-section"><div class="sw-fp-dochtml-notice">This is a' .
    ' display-only HTML block. It cannot be edited here. Click Delete to remove it, or Close to go' .
    ' back.</div></div>\';' . "\n";
echo '            } else {' . "\n";
echo '                // ---- Type selector (not heading) ----' . "\n";
echo '                if (!isHeading) {' . "\n";
echo '                    h += \'<div class="sw-fp-row">\';' . "\n";
echo '                    h += \'<label class="sw-fp-label">Type</label>\';' . "\n";
echo '                    h += \'<select class="sw-fp-select" id="sw-fp-type">\';' . "\n";
echo '                    var opts = [[\'text\',\'Short answer\'],[\'long\',\'Extended' .
    ' response\'],[\'yesno\',\'Yes / No\'],[\'rating\',\'Rating' .
    ' scale\'],[\'table\',\'Table\'],[\'heading\',\'Section heading\'],[\'image\',\'Embedded' .
    ' image\'],[\'video\',\'YouTube video\']];' . "\n";
echo '                    for (var oi = 0; oi < opts.length; oi++) {' . "\n";
echo '                        h += \'<option value="\' + opts[oi][0] + \'"\' + (opts[oi][0] === qtype ? \'' .
    ' selected\' : \'\') + \'>\' + opts[oi][1] + \'</option>\';' . "\n";
echo '                    }' . "\n";
echo '                    h += \'</select></div>\';' . "\n";
echo '                    // Label + Marks' . "\n";
echo '                    h += \'<div class="sw-fp-row sw-fp-row-2col">\';' . "\n";
echo '                    h += \'<div><label class="sw-fp-label">Label</label><input class="sw-fp-input"' .
    ' type="text" id="sw-fp-label" value="\' + _esc(label) + \'" placeholder="e.g. Q1"></div>\';' . "\n";
echo '                    h += \'<div><label class="sw-fp-label">Marks</label><input class="sw-fp-input"' .
    ' type="number" id="sw-fp-marks" value="\' + marks + \'" min="0.5" step="0.5"' .
    ' style="width:70px"></div>\';' . "\n";
echo '                    h += \'</div>\';' . "\n";
echo '                } else {' . "\n";
echo '                    h += \'<div class="sw-fp-row"><label class="sw-fp-label">Label (optional)</label>\';' . "\n";
echo '                    h += \'<input class="sw-fp-input" type="text" id="sw-fp-label" value="\' +' .
    ' _esc(label) + \'" placeholder="e.g. Task 1"></div>\';' . "\n";
echo '                }' . "\n";
echo '                // Question text (not image/video)' . "\n";
echo '                if (!isDisplay) {' . "\n";
echo '                    h += \'<div class="sw-fp-row"><label class="sw-fp-label">\' + (isHeading ? \'Heading' .
    ' text\' : \'Question text\') + \'</label>\';' . "\n";
echo '                    h += \'<div class="sw-fp-rte-wrap">\';' . "\n";
echo '                    h += \'<div class="sw-fp-rte-toolbar">\';' . "\n";
echo '                    h += \'<button type="button" class="sw-fp-rte-btn" data-cmd="bold"><strong>B</strong></button>\';' . "\n";
echo '                    h += \'<button type="button" class="sw-fp-rte-btn" data-cmd="italic"><em>I</em></button>\';' . "\n";
echo '                    h += \'<button type="button" class="sw-fp-rte-btn" data-cmd="underline"><u>U</u></button>\';' . "\n";
echo '                    h += \'<span class="sw-fp-rte-sep"></span>\';' . "\n";
echo '                    h += \'<button type="button" class="sw-fp-rte-btn"' .
    ' data-cmd="insertUnorderedList">&#8226; list</button>\';' . "\n";
echo '                    h += \'<button type="button" class="sw-fp-rte-btn" data-cmd="removeFormat">&#10005;</button>\';' . "\n";
echo '                    h += \'</div>\';' . "\n";
echo '                    h += \'<div class="sw-fp-rte-editor" id="sw-fp-qtext" contenteditable="true">\' +' .
    ' questiontext + \'</div>\';' . "\n";
echo '                    h += \'</div></div>\';' . "\n";
echo '                }' . "\n";
echo '                // Image zone' . "\n";
echo '                if (isImage) {' . "\n";
echo '                    h += \'<div class="sw-fp-row"><label class="sw-fp-label">Image</label>\';' . "\n";
echo '                    if (imgData)' .
    ' { h += \'<img class="sw-fp-img-preview" id="sw-fp-img-preview" src="\' + _esc(imgData) + \'" alt="">\'; }' . "\n";
echo '                    else        ' .
    ' { h += \'<img class="sw-fp-img-preview" id="sw-fp-img-preview" src="" alt="" style="display:none">\'; }' . "\n";
echo '                    h += \'<input type="hidden" id="sw-fp-img-data" value="\' + _esc(imgData) + \'">\';' . "\n";
echo '                    h += \'<div class="sw-fp-img-paste" id="sw-fp-img-paste" tabindex="0">Click here,' .
    ' then paste an image (Ctrl+V)</div>\';' . "\n";
echo '                    h += \'<label class="sw-fp-img-upload-label">Or upload file<input type="file"' .
    ' id="sw-fp-img-file" accept="image/*" style="display:none"></label>\';' . "\n";
echo '                    h += \'</div>\';' . "\n";
echo '                }' . "\n";
echo '                // Video zone' . "\n";
echo '                if (isVideo) {' . "\n";
echo '                    h += \'<div class="sw-fp-row"><label class="sw-fp-label">YouTube URL</label>\';' . "\n";
echo '                    h += \'<input class="sw-fp-input" type="url" id="sw-fp-vid-url" value="\' +' .
    ' _esc(vidUrl) + \'" placeholder="https://www.youtube.com/watch?v=...">\';' . "\n";
echo '                    h += \'<div id="sw-fp-vid-preview" class="sw-fp-vid-preview"></div></div>\';' . "\n";
echo '                }' . "\n";
echo '                // Model + rubric (not heading, not display)' . "\n";
echo '                if (!isHeading && !isDisplay) {' . "\n";
echo '                    h += \'<div class="sw-fp-row"><label class="sw-fp-label">Model answer</label>\';' . "\n";
echo '                    h += \'<textarea class="sw-fp-textarea" id="sw-fp-model" rows="3" placeholder="Model' .
    ' answer for AI marking...">\' + _escT(model_answer) + \'</textarea></div>\';' . "\n";
echo '                    h += \'<div class="sw-fp-row"><label class="sw-fp-label">Marking notes / rubric</label>\';' . "\n";
echo '                    h += \'<textarea class="sw-fp-textarea" id="sw-fp-rubric" rows="2"' .
    ' placeholder="Guidance for AI and teacher...">\' + _escT(rubric_notes) + \'</textarea></div>\';' . "\n";
echo '                }' . "\n";
echo '            }' . "\n";
echo '            fpBody.innerHTML = h;' . "\n";
echo '            // bind RTE toolbar' . "\n";
echo '            var rteToolbar = fpBody.querySelector(\'.sw-fp-rte-toolbar\');' . "\n";
echo '            var rteEditor  = fpBody.querySelector(\'#sw-fp-qtext\');' . "\n";
echo '            if (rteToolbar && rteEditor) {' . "\n";
echo '                rteToolbar.querySelectorAll(\'.sw-fp-rte-btn\').forEach(function (btn) {' . "\n";
echo '                    btn.addEventListener(\'mousedown\', function (e) {' . "\n";
echo '                        e.preventDefault();' . "\n";
echo '                        document.execCommand(btn.dataset.cmd, false, null);' . "\n";
echo '                        rteEditor.focus();' . "\n";
echo '                    });' . "\n";
echo '                });' . "\n";
echo '            }' . "\n";
echo '            // bind type selector change → rebuild' . "\n";
echo '            var typeSelect = fpBody.querySelector(\'#sw-fp-type\');' . "\n";
echo '            if (typeSelect) {' . "\n";
echo '                typeSelect.addEventListener(\'change\', function () {' . "\n";
echo '                    buildBody(qid, typeSelect.value);' . "\n";
echo '                });' . "\n";
echo '            }' . "\n";
echo '            // bind video URL live preview' . "\n";
echo '            var vidInput   = fpBody.querySelector(\'#sw-fp-vid-url\');' . "\n";
echo '            var vidPreview = fpBody.querySelector(\'#sw-fp-vid-preview\');' . "\n";
echo '            if (vidInput && vidPreview) {' . "\n";
echo '                function _updateVid() {' . "\n";
echo '                    var m =' .
    ' ' .
        'vidInput.value.match(/(?:youtube\\.com\\/(?:watch\\?(?:[^&\\s]*&)*v=|embed\\/|shorts\\/)|' .
            'youtu\\.be\\/)([A-Za-z0-9_\\-]{11})/);' . "\n";
echo '                    if (m) {' . "\n";
echo '                        vidPreview.innerHTML = \'<div class="sw-video-responsive"><iframe' .
    ' class="sw-youtube-embed" src="https://www.youtube.com/embed/\' + m[1] + \'" frameborder="0"' .
    ' allowfullscreen></iframe></div>\';' . "\n";
echo '                    } else { vidPreview.innerHTML = \'\'; }' . "\n";
echo '                }' . "\n";
echo '                vidInput.addEventListener(\'input\', _updateVid);' . "\n";
echo '                _updateVid();' . "\n";
echo '            }' . "\n";
echo '            // bind image paste/upload' . "\n";
echo '            var imgPasteEl  = fpBody.querySelector(\'#sw-fp-img-paste\');' . "\n";
echo '            var imgFileEl   = fpBody.querySelector(\'#sw-fp-img-file\');' . "\n";
echo '            var imgDataEl   = fpBody.querySelector(\'#sw-fp-img-data\');' . "\n";
echo '            var imgPreviewEl= fpBody.querySelector(\'#sw-fp-img-preview\');' . "\n";
echo '            function _loadImg(file) {' . "\n";
echo '                if (!file || !file.type.match(/^image\\//)) { return; }' . "\n";
echo '                var reader = new FileReader();' . "\n";
echo '                reader.onload = function (ev) {' . "\n";
echo '                    var uri = ev.target.result;' . "\n";
echo '                    if (imgDataEl)    { imgDataEl.value = uri; }' . "\n";
echo '                    if (imgPreviewEl) { imgPreviewEl.src = uri; imgPreviewEl.style.display = \'block\'; }' . "\n";
echo '                };' . "\n";
echo '                reader.readAsDataURL(file);' . "\n";
echo '            }' . "\n";
echo '            if (imgPasteEl) {' . "\n";
echo '                imgPasteEl.addEventListener(\'paste\', function (e) {' . "\n";
echo '                    var items = (e.clipboardData || e.originalEvent.clipboardData).items;' . "\n";
echo '                    for (var i = 0; i < items.length; i++) {' . "\n";
echo '                        if (items[i].kind === \'file\')' .
    ' { _loadImg(items[i].getAsFile()); e.preventDefault(); return; }' . "\n";
echo '                    }' . "\n";
echo '                });' . "\n";
echo '                imgPasteEl.addEventListener(\'dragover\', function (e) { e.preventDefault(); });' . "\n";
echo '                imgPasteEl.addEventListener(\'drop\', function (e) {' . "\n";
echo '                    e.preventDefault();' . "\n";
echo '                    if (e.dataTransfer.files.length) { _loadImg(e.dataTransfer.files[0]); }' . "\n";
echo '                });' . "\n";
echo '            }' . "\n";
echo '            if (imgFileEl) {' . "\n";
echo '                imgFileEl.addEventListener(\'change\', function () {' . "\n";
echo '                    if (imgFileEl.files.length) { _loadImg(imgFileEl.files[0]); }' . "\n";
echo '                });' . "\n";
echo '            }' . "\n";
echo '        }' . "\n";
echo '        // ---- save ----' . "\n";
echo '        function savePanel() {' . "\n";
echo '            if (!_curQid) { return; }' . "\n";
echo '            var isDochtml = _curItem && _curItem.dataset.qtype === \'dochtml\';' . "\n";
echo '            if (isDochtml) { closePanel(); return; } // dochtml blocks are display-only' . "\n";
echo '            var typeEl   = fpBody.querySelector(\'#sw-fp-type\');' . "\n";
echo '            var labelEl  = fpBody.querySelector(\'#sw-fp-label\');' . "\n";
echo '            var marksEl  = fpBody.querySelector(\'#sw-fp-marks\');' . "\n";
echo '            var qtextEl  = fpBody.querySelector(\'#sw-fp-qtext\');' . "\n";
echo '            var modelEl  = fpBody.querySelector(\'#sw-fp-model\');' . "\n";
echo '            var rubricEl = fpBody.querySelector(\'#sw-fp-rubric\');' . "\n";
echo '            var imgDE    = fpBody.querySelector(\'#sw-fp-img-data\');' . "\n";
echo '            var vidUE    = fpBody.querySelector(\'#sw-fp-vid-url\');' . "\n";
echo '            var qtype = typeEl ? typeEl.value : (_curItem ? _curItem.dataset.qtype : \'text\');' . "\n";
echo '            var isHeading = (qtype === \'heading\');' . "\n";
echo '            var isImage   = (qtype === \'image\');' . "\n";
echo '            var isVideo   = (qtype === \'video\');' . "\n";
echo '            var questiontext = \'\';' . "\n";
echo '            if (isImage)      { questiontext = imgDE  ? imgDE.value        : \'\'; }' . "\n";
echo '            else if (isVideo) { questiontext = vidUE  ? vidUE.value.trim() : \'\'; }' . "\n";
echo '            else if (qtextEl) { questiontext = qtextEl.innerHTML; }' . "\n";
echo '            var q = {' . "\n";
echo '                id:           parseInt(_curQid, 10),' . "\n";
echo '                qtype:        qtype,' . "\n";
echo '                label:        labelEl  ? labelEl.value                   : \'\',' . "\n";
echo '                questiontext: questiontext,' . "\n";
echo '                marks:        isHeading ? 0 : (marksEl  ? (parseFloat(marksEl.value) || 1) : 1),' . "\n";
echo '                model_answer: modelEl  ? modelEl.value                   : \'\',' . "\n";
echo '                rubric_notes: rubricEl ? rubricEl.value                  : \'\'' . "\n";
echo '            };' . "\n";
echo '            fpSaveBtn.disabled = true;' . "\n";
echo '            fpSaveBtn.textContent = \'Saving\\u2026\';' . "\n";
echo '            ajax({action:\'save_questions\', cmid:CMID, questions:JSON.stringify([q])}, function (data) {' . "\n";
echo '                fpSaveBtn.disabled = false;' . "\n";
echo '                fpSaveBtn.textContent = \'Save\';' . "\n";
echo '                if (data.success) {' . "\n";
echo '                    _updateDocItem(_curQid, q);' . "\n";
echo '                    _updateCardItem(_curQid, q);' . "\n";
echo '                    closePanel();' . "\n";
echo '                } else {' . "\n";
echo '                    alert(\'Save failed: \' + (data.error || \'unknown error\'));' . "\n";
echo '                }' . "\n";
echo '            });' . "\n";
echo '        }' . "\n";
echo '        // ---- update doc view item after save ----' . "\n";
echo '        function _updateDocItem(qid, q) {' . "\n";
echo '            var item = document.querySelector(\'.sw-dv-item[data-qid="\' + qid + \'"]\');' . "\n";
echo '            if (!item) { return; }' . "\n";
echo '            item.dataset.qtype = q.qtype;' . "\n";
echo '            // Label / num' . "\n";
echo '            var numEl = item.querySelector(\'.sw-dv-q-num\');' . "\n";
echo '            if (numEl && q.label) { numEl.textContent = q.label; }' . "\n";
echo '            // Marks' . "\n";
echo '            var marksEl = item.querySelector(\'.sw-dv-q-marks\');' . "\n";
echo '            if (marksEl) { marksEl.textContent = q.marks + \' \' + (q.marks == 1 ? \'mark\' : \'marks\'); }' . "\n";
echo '            // Question text' . "\n";
echo '            var qtEl = item.querySelector(\'.sw-dv-q-text\');' . "\n";
echo '            if (qtEl) { qtEl.innerHTML = q.questiontext; }' . "\n";
echo '            // Heading body' . "\n";
echo '            var hdgEl = item.querySelector(\'.sw-dv-heading-body\');' . "\n";
echo '            if (hdgEl) { hdgEl.innerHTML = q.questiontext; }' . "\n";
echo '            // Image preview' . "\n";
echo '            if (q.qtype === \'image\') {' . "\n";
echo '                var imgEl = item.querySelector(\'.sw-dv-image-preview\');' . "\n";
echo '                if (imgEl) { imgEl.src = q.questiontext; imgEl.style.display = \'block\'; }' . "\n";
echo '                var emptyEl = item.querySelector(\'.sw-dv-image-empty\');' . "\n";
echo '                if (emptyEl) { emptyEl.style.display = \'none\'; }' . "\n";
echo '            }' . "\n";
echo '            // Video preview' . "\n";
echo '            if (q.qtype === \'video\') {' . "\n";
echo '                var m =' .
    ' ' .
        '(q.questiontext||\'\').match(/(?:youtube\\.com\\/(?:watch\\?(?:[^&\\s]*&)*v=|embed\\/|shorts\\/)|' .
            'youtu\\.be\\/)([A-Za-z0-9_\\-]{11})/);' . "\n";
echo '                var vidWrap = item.querySelector(\'.sw-video-responsive\');' . "\n";
echo '                if (m && vidWrap) {' . "\n";
echo '                    vidWrap.innerHTML = \'<iframe class="sw-youtube-embed"' .
    ' src="https://www.youtube.com/embed/\' + m[1] + \'" frameborder="0"' .
    ' allowfullscreen></iframe>\';' . "\n";
echo '                }' . "\n";
echo '            }' . "\n";
echo '            // Table re-render — rebuild sw-stable HTML from updated model_answer JSON' . "\n";
echo '            if (q.qtype === \'table\') {' . "\n";
echo '                var tblWrap = item.querySelector(\'.sw-stable-wrap, .sw-dv-table-live\');' . "\n";
echo '                if (tblWrap) {' . "\n";
echo '                    var tblDef2 = null;' . "\n";
echo '                    if (q.model_answer) {' . "\n";
echo '                        try { tblDef2 = JSON.parse(q.model_answer); } catch (e2) { tblDef2 = null; }' . "\n";
echo '                        if (!tblDef2 || !tblDef2.sw_table) { tblDef2 = null; }' . "\n";
echo '                    }' . "\n";
echo '                    if (tblDef2) {' . "\n";
echo '                        var hdrBg2 = String(tblDef2.header_bg || \'#334155\').replace(/[^#a-zA-Z0-9]/g, \'\');' . "\n";
echo '                        var tHtml = \'<table class="sw-stable">\';' . "\n";
echo '                        if (tblDef2.headers && tblDef2.headers.length) {' . "\n";
echo '                            tHtml += \'<thead><tr>\';' . "\n";
echo '                            for (var thi = 0; thi < tblDef2.headers.length; thi++) {' . "\n";
echo '                                tHtml += \'<th class="sw-stable-th" style="background:\' + hdrBg2 +' .
    ' \'">\' + _esc(tblDef2.headers[thi]) + \'</th>\';' . "\n";
echo '                            }' . "\n";
echo '                            tHtml += \'</tr></thead>\';' . "\n";
echo '                        }' . "\n";
echo '                        tHtml += \'<tbody>\';' . "\n";
echo '                        var tRows = tblDef2.rows || [];' . "\n";
echo '                        for (var tri = 0; tri < tRows.length; tri++) {' . "\n";
echo '                            tHtml += \'<tr class="\' + (tri % 2 === 0 ? \'sw-stable-even\' :' .
    ' \'sw-stable-odd\') + \'">\';' . "\n";
echo '                            for (var tci = 0; tci < tRows[tri].length; tci++) {' . "\n";
echo '                                var tc = tRows[tri][tci];' . "\n";
echo '                                if (tc.e) {' . "\n";
echo '                                    tHtml += \'<td class="sw-stable-td sw-stable-td-input"><input' .
    ' class="sw-stable-cell" type="text" readonly placeholder="..."></td>\';' . "\n";
echo '                                } else {' . "\n";
echo '                                    tHtml += \'<td class="sw-stable-td sw-stable-td-fixed">\' + _esc(tc.v' .
    ' || \'\') + \'</td>\';' . "\n";
echo '                                }' . "\n";
echo '                            }' . "\n";
echo '                            tHtml += \'</tr>\';' . "\n";
echo '                        }' . "\n";
echo '                        tHtml += \'</tbody></table>\';' . "\n";
echo '                        tblWrap.className = \'sw-answer-wrap sw-stable-wrap sw-dv-table-live\';' . "\n";
echo '                        tblWrap.innerHTML = tHtml;' . "\n";
echo '                    }' . "\n";
echo '                }' . "\n";
echo '            }' . "\n";
echo '        }' . "\n";
echo '        // ---- mirror changes to hidden card list ----' . "\n";
echo '        function _updateCardItem(qid, q) {' . "\n";
echo '            var card = document.querySelector(\'#sw-q-list .sw-q-item[data-qid="\' + qid + \'"]\');' . "\n";
echo '            if (!card) { return; }' . "\n";
echo '            var ci_label  = card.querySelector(\'.sw-q-label-input\');' . "\n";
echo '            var ci_type   = card.querySelector(\'.sw-q-type-select\');' . "\n";
echo '            var ci_marks  = card.querySelector(\'.sw-q-item-marks-input\');' . "\n";
echo '            var ci_model  = card.querySelector(\'.sw-q-model-input\');' . "\n";
echo '            var ci_rubric = card.querySelector(\'.sw-q-rubric-input\');' . "\n";
echo '            var ci_text   = card.querySelector(\'.sw-q-text-input\');' . "\n";
echo '            var ci_img    = card.querySelector(\'.sw-img-data-input\');' . "\n";
echo '            var ci_vid    = card.querySelector(\'.sw-video-url-input\');' . "\n";
echo '            if (ci_label)  { ci_label.value   = q.label; }' . "\n";
echo '            if (ci_type)   { ci_type.value    = q.qtype; }' . "\n";
echo '            if (ci_marks)  { ci_marks.value   = q.marks; }' . "\n";
echo '            if (ci_model)  { ci_model.value   = q.model_answer; }' . "\n";
echo '            if (ci_rubric) { ci_rubric.value  = q.rubric_notes; }' . "\n";
echo '            if (q.qtype === \'image\' && ci_img)  { ci_img.value  = q.questiontext; }' . "\n";
echo '            else if (q.qtype === \'video\' && ci_vid) { ci_vid.value = q.questiontext; }' . "\n";
echo '            else if (ci_text) { ci_text.innerHTML = q.questiontext; }' . "\n";
echo '        }' . "\n";
echo '        // ---- click on document view items ----' . "\n";
echo '        var dvPaper = document.getElementById(\'sw-dv-paper\');' . "\n";
echo '        if (dvPaper) {' . "\n";
echo '            dvPaper.addEventListener(\'click\', function (e) {' . "\n";
echo '                var delBtn = e.target.closest(\'.sw-dv-delete-btn\');' . "\n";
echo '                if (delBtn) {' . "\n";
echo '                    var dqid = delBtn.dataset.qid;' . "\n";
echo '                    var dvDelItem = delBtn.closest(\'.sw-dv-item\');' . "\n";
echo '                    var dvDelQtype = dvDelItem ? dvDelItem.dataset.qtype : \'\';' . "\n";
echo '                    var dvDelMsg = (dvDelQtype === \'dochtml\')' . "\n";
echo '                        ? \'Remove this HTML display block? This cannot be undone.\'' . "\n";
echo '                        : \'Delete this item permanently? This cannot be undone.\';' . "\n";
echo '                    if (!confirm(dvDelMsg)) { return; }' . "\n";
echo '                    ajax({action:\'delete_question\', cmid:CMID, qid:dqid}, function (rsp) {' . "\n";
echo '                        if (rsp.success) {' . "\n";
echo '                            var dvItem = document.querySelector(\'.sw-dv-item[data-qid="\' + dqid + \'"]\');' . "\n";
echo '                            if (dvItem) { dvItem.parentNode.removeChild(dvItem); }' . "\n";
echo '                            var card = document.querySelector(\'#sw-q-list .sw-q-item[data-qid="\' + dqid + \'"]\');' . "\n";
echo '                            if (card)   { card.parentNode.removeChild(card); }' . "\n";
echo '                        } else { alert(\'Could not delete: \' + (rsp.error || \'unknown\')); }' . "\n";
echo '                    });' . "\n";
echo '                    return;' . "\n";
echo '                }' . "\n";
echo '                var item = e.target.closest(\'.sw-dv-item\');' . "\n";
echo '                if (item && item.dataset.qid) { openPanel(item.dataset.qid, item); }' . "\n";
echo '            });' . "\n";
echo '        }' . "\n";
echo '        // ---- delete from panel ----' . "\n";
echo '        if (fpDeleteBtn) {' . "\n";
echo '            fpDeleteBtn.addEventListener(\'click\', function () {' . "\n";
echo '                if (!_curQid) { return; }' . "\n";
echo '                var fpDelIsDochtml = _curItem && _curItem.dataset.qtype === \'dochtml\';' . "\n";
echo '                var fpDelMsg = fpDelIsDochtml' . "\n";
echo '                    ? \'Remove this HTML display block? This cannot be undone.\'' . "\n";
echo '                    : \'Delete this item permanently? This cannot be undone.\';' . "\n";
echo '                if (!confirm(fpDelMsg)) { return; }' . "\n";
echo '                ajax({action:\'delete_question\', cmid:CMID, qid:_curQid}, function (rsp) {' . "\n";
echo '                    if (rsp.success) {' . "\n";
echo '                        var dvItem = document.querySelector(\'.sw-dv-item[data-qid="\' + _curQid + \'"]\');' . "\n";
echo '                        if (dvItem) { dvItem.parentNode.removeChild(dvItem); }' . "\n";
echo '                        var card = document.querySelector(\'#sw-q-list .sw-q-item[data-qid="\' + _curQid + \'"]\');' . "\n";
echo '                        if (card)   { card.parentNode.removeChild(card); }' . "\n";
echo '                        closePanel();' . "\n";
echo '                    } else { alert(\'Could not delete: \' + (rsp.error || \'unknown\')); }' . "\n";
echo '                });' . "\n";
echo '            });' . "\n";
echo '        }' . "\n";
echo '        // ---- close / save bindings ----' . "\n";
echo '        if (fpClose)    { fpClose.addEventListener(\'click\', closePanel); }' . "\n";
echo '        if (fpCancel)   { fpCancel.addEventListener(\'click\', closePanel); }' . "\n";
echo '        if (fpBackdrop) { fpBackdrop.addEventListener(\'click\', closePanel); }' . "\n";
echo '        if (fpSaveBtn)  { fpSaveBtn.addEventListener(\'click\', savePanel); }' . "\n";
echo '        // Close on Escape (panel only — do not conflict with preview overlay)' . "\n";
echo '        document.addEventListener(\'keydown\', function (e) {' . "\n";
echo '            if (e.key === \'Escape\' && fpEl.style.display !== \'none\') {' . "\n";
echo '                closePanel();' . "\n";
echo '                e.stopPropagation();' . "\n";
echo '            }' . "\n";
echo '        }, true);' . "\n";
echo '    })();' . "\n";
echo '});' . "\n";
echo '</script>' . "\n";

echo $OUTPUT->footer();
