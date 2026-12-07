/**
 * AI Smart Workbook - Student workbook AMD module.
 * Auto-save on input (debounced), submit with confirmation.
 * Supports: text/long textareas, yes/no radios, rating radios, table grids.
 * Re-answer mode: only unlocked questions are auto-saved.
 *
 * @module mod_smartworkbook/smartworkbook
 */
define('mod_smartworkbook/smartworkbook', ['core/notification'], function(Notification) {

    var CMID = 0;
    // eslint-disable-next-line no-unused-vars
    var WB_ID = 0;
    var IS_SUBMITTED = false;
    var IS_REANSWER = false;
    var AJAX_URL = M.cfg.wwwroot + '/mod/smartworkbook/ajax.php';
    var debounceTimers = {};

    /**
     * Show a save indicator next to the answer field.
     * @param {number|string} qid
     * @param {string} state
     * @param {string} text
     */
    function showIndicator(qid, state, text) {
        var el = document.getElementById('sw-saved-' + qid);
        if (!el) {
            return;
        }
        el.className = 'sw-save-indicator ' + (state || '');
        el.textContent = text || '';
    }

    /**
     * Save a single response via fetch POST (shows per-field indicator).
     * @param {number|string} qid
     * @param {string} answer
     */
    function saveResponse(qid, answer) {
        showIndicator(qid, 'saving', 'Saving...');
        var params = new URLSearchParams({
            action: 'save_response',
            cmid: CMID,
            questionid: qid,
            answer: answer,
            sesskey: M.cfg.sesskey
        });
        fetch(AJAX_URL, {method: 'POST', body: params})
            .then(function(r) {
                return r.json();
            })
            .then(function(data) {
                // eslint-disable-next-line promise/always-return
                if (data.success) {
                    showIndicator(qid, '', 'Saved');
                    setTimeout(function() {
                        showIndicator(qid, '', '');
}, 2000);
                } else {
                    showIndicator(qid, 'error', 'Save failed');
                }
            })
            .catch(function() {
                showIndicator(qid, 'error', 'Save failed');
            });
    }

    /**
     * Save a single response silently (no per-field indicator) — returns a Promise.
     * Used by saveAll() so the "Save progress" button can await all saves at once.
     * @param {number|string} qid
     * @param {string} answer
     */
    function saveResponseSilent(qid, answer) {
        var params = new URLSearchParams({
            action: 'save_response',
            cmid: CMID,
            questionid: qid,
            answer: answer,
            sesskey: M.cfg.sesskey
        });
        return fetch(AJAX_URL, {method: 'POST', body: params}).then(function(r) {
            return r.json();
        });
    }

    /**
     * Collect the current value of every editable field and save them all at once.
     * Called when the student clicks the "Save progress" button.
     */
    function collectSavePromises() {
        var promises = [];

        // Text / long-answer textareas
        document.querySelectorAll('.sw-answer-text').forEach(function(ta) {
            if (ta.readOnly) {
                return;
            }
            promises.push(saveResponseSilent(ta.dataset.qid, ta.value));
        });

        // Yes/No and Rating radios — only save the checked one per group
        var seen = {};
        var checkedradios = '.sw-yesno input[type=radio]:checked, .sw-rating input[type=radio]:checked';
        document.querySelectorAll(checkedradios).forEach(function(radio) {
            if (radio.disabled) {
                return;
            }
            var name = radio.getAttribute('name');
            var qid = name.replace('yesno_', '').replace('rating_', '');
            if (!seen[qid]) {
                seen[qid] = true;
                promises.push(saveResponseSilent(qid, radio.value));
            }
        });

        // Legacy 2-column table grids — serialise into JSON array
        document.querySelectorAll('.sw-table-input-grid').forEach(function(table) {
            var qid = table.dataset.qid;
            var rowMap = {};
            var hasEditable = false;
            table.querySelectorAll('.sw-table-cell').forEach(function(cell) {
                if (cell.readOnly) {
                    return;
                }
                hasEditable = true;
                var row = parseInt(cell.dataset.row, 10);
                var col = cell.dataset.col;
                if (!rowMap[row]) {
                    rowMap[row] = {};
                }
                rowMap[row][col] = cell.value;
            });
            if (!hasEditable) {
                return;
            }
            var keys = Object.keys(rowMap).map(Number).sort(function(a, b) {
                return a - b;
            });
            var rowsArr = [];
            keys.forEach(function(k) {
                rowsArr.push(rowMap[k]);
            });
            promises.push(saveResponseSilent(qid, JSON.stringify(rowsArr)));
        });

        // Structured multi-column tables (.sw-stable) — serialise key→value map
        document.querySelectorAll('.sw-stable').forEach(function(table) {
            var qid = table.dataset.qid;
            var cellMap = {};
            var hasEditable = false;
            table.querySelectorAll('.sw-stable-cell').forEach(function(cell) {
                if (cell.readOnly) {
                    return;
                }
                hasEditable = true;
                cellMap[cell.dataset.key] = cell.value;
            });
            if (!hasEditable) {
                return;
            }
            promises.push(saveResponseSilent(qid, JSON.stringify(cellMap)));
        });

        return promises;
    }

    /**
     * Cancel any pending debounced autosaves (their values are re-sent by collectSavePromises()).
     */
    function clearPendingAutosaves() {
        Object.keys(debounceTimers).forEach(function(qid) {
            clearTimeout(debounceTimers[qid]);
            delete debounceTimers[qid];
        });
    }

    /**
     *
     * @param {HTMLElement} btn
     */
    function saveAll(btn) {
        btn.disabled = true;
        var origText = btn.textContent;
        btn.textContent = 'Saving...';

        clearPendingAutosaves();
        var promises = collectSavePromises();

        // Group member names (non-blocking, runs in parallel with responses)
        saveMeta();

        // eslint-disable-next-line promise/always-return
        Promise.all(promises).then(function() {
            btn.textContent = 'Saved!';
            setTimeout(function() {
                btn.disabled = false;
                btn.textContent = origText;
            }, 2000);
        }).catch(function() {
            btn.disabled = false;
            btn.textContent = origText;
        });
    }

    /**
     * Bind the "Save progress" button(s).
     * Uses a class selector so the button can appear at multiple positions
     * (e.g. top and bottom of the workbook) without duplicate IDs.
     */
    function bindSaveAll() {
        document.querySelectorAll('.sw-save-all-btn').forEach(function(btn) {
            btn.addEventListener('click', function() {
                saveAll(btn);
            });
        });
    }

    /**
     * Bind auto-save to all answer textareas (skips readonly).
     */
    function bindAutoSave() {
        var textareas = document.querySelectorAll('.sw-answer-text');
        textareas.forEach(function(ta) {
            if (ta.readOnly) {
                return;
            }
            var qid = ta.dataset.qid;
            ta.addEventListener('input', function() {
                clearTimeout(debounceTimers[qid]);
                showIndicator(qid, 'saving', '...');
                debounceTimers[qid] = setTimeout(function() {
                    saveResponse(qid, ta.value);
                }, 800);
            });
        });

        // Yes/No and Rating radio buttons (skip disabled)
        var radios = document.querySelectorAll('.sw-yesno input[type=radio], .sw-rating input[type=radio]');
        radios.forEach(function(radio) {
            if (radio.disabled) {
                return;
            }
            radio.addEventListener('change', function() {
                var name = radio.getAttribute('name');
                var qid = name.replace('yesno_', '').replace('rating_', '');
                saveResponse(qid, radio.value);
            });
        });
    }

    /**
     * Bind auto-save to legacy 2-column table grid cells (skips readonly).
     * Serialises all cells for the question into a JSON array.
     */
    function bindTableAutoSave() {
        var tables = document.querySelectorAll('.sw-table-input-grid');
        tables.forEach(function(table) {
            var qid = table.dataset.qid;
            table.querySelectorAll('.sw-table-cell').forEach(function(cell) {
                if (cell.readOnly) {
                    return;
                }
                cell.addEventListener('input', function() {
                    clearTimeout(debounceTimers[qid]);
                    showIndicator(qid, 'saving', '...');
                    debounceTimers[qid] = setTimeout(function() {
                        var rowMap = {};
                        // eslint-disable-next-line max-nested-callbacks
                        table.querySelectorAll('.sw-table-cell').forEach(function(c) {
                            var row = parseInt(c.dataset.row, 10);
                            var col = c.dataset.col;
                            if (!rowMap[row]) {
                                rowMap[row] = {};
                            }
                            rowMap[row][col] = c.value;
                        });
                        var rowsArr = [];
                        // eslint-disable-next-line max-nested-callbacks
                        var keys = Object.keys(rowMap).map(Number).sort(function(a, b) {
                            return a - b;
                        });
                        // eslint-disable-next-line max-nested-callbacks
                        keys.forEach(function(k) {
                            rowsArr.push(rowMap[k]);
                        });
                        saveResponse(qid, JSON.stringify(rowsArr));
                    }, 800);
                });
            });
        });
    }

    /**
     * Bind auto-save to structured multi-column table cells (.sw-stable).
     * Serialises editable cells as a key→value map: {"ri,ci": "value"}.
     */
    function bindStructuredTableAutoSave() {
        document.querySelectorAll('.sw-stable').forEach(function(table) {
            var qid = table.dataset.qid;
            table.querySelectorAll('.sw-stable-cell').forEach(function(cell) {
                if (cell.readOnly) {
                    return;
                }
                cell.addEventListener('input', function() {
                    clearTimeout(debounceTimers[qid]);
                    showIndicator(qid, 'saving', '...');
                    debounceTimers[qid] = setTimeout(function() {
                        var cellMap = {};
                        // eslint-disable-next-line max-nested-callbacks
                        table.querySelectorAll('.sw-stable-cell').forEach(function(c) {
                            cellMap[c.dataset.key] = c.value;
                        });
                        saveResponse(qid, JSON.stringify(cellMap));
                    }, 800);
                });
            });
        });
    }

    /**
     * Collect all group-member inputs and POST to save_meta.
     */
    function saveMeta() {
        var inputs = document.querySelectorAll('.sw-group-member-input');
        if (!inputs.length) {
            return;
        }
        var meta = {};
        inputs.forEach(function(inp) {
            meta[inp.dataset.key] = inp.value;
        });
        var indicator = document.getElementById('sw-gm-saved');
        if (indicator) {
            indicator.textContent = '...';
        }
        var params = new URLSearchParams({
            action:  'save_meta',
            cmid:    CMID,
            meta:    JSON.stringify(meta),
            sesskey: M.cfg.sesskey
        });
        fetch(AJAX_URL, {method: 'POST', body: params})
            .then(function(r) {
                return r.json();
            })
            .then(function(data) {
                // eslint-disable-next-line promise/always-return
                if (indicator) {
                    indicator.textContent = data.success ? 'Saved' : 'Save failed';
                    setTimeout(function() {
                        if (indicator) {
                        indicator.textContent = '';
                    }
}, 2000);
                }
            })
            .catch(function() {
                if (indicator) {
                    indicator.textContent = 'Save failed';
                }
            });
    }

    /**
     * Bind auto-save to group member name inputs (debounced, skips readonly).
     */
    function bindGroupMembers() {
        var inputs = document.querySelectorAll('.sw-group-member-input');
        if (!inputs.length) {
            return;
        }
        var gmTimer;
        inputs.forEach(function(inp) {
            if (inp.readOnly) {
                return;
            }
            inp.addEventListener('input', function() {
                clearTimeout(gmTimer);
                gmTimer = setTimeout(saveMeta, 800);
            });
        });
    }

    /**
     * Bind the submit / resubmit button.
     */
    function bindSubmit() {
        var btn = document.getElementById('sw-submit-btn');
        if (!btn) {
            return;
        }
        var confirmMsg = IS_REANSWER
            ? 'Are you sure you want to resubmit? Only the flagged questions will be re-marked.'
            : 'Are you sure you want to submit? You will not be able to change your answers after submitting.';
        btn.addEventListener('click', function() {
            // eslint-disable-next-line no-alert
            if (!confirm(confirmMsg)) {
                return;
            }
            btn.disabled = true;
            btn.innerHTML = '<span class="sw-spinner"></span> Submitting...';
            // Flush every editable answer first so nothing typed in the last
            // debounce window is lost (a save arriving after submit is rejected).
            clearPendingAutosaves();
            Promise.all(collectSavePromises())
                .then(function(results) {
                    var failed = results.filter(function(res) {
                        return !res || (!res.success && res.error !== 'question_locked');
                    });
                    if (failed.length) {
                        // eslint-disable-next-line promise/always-return
                        throw new Error((failed[0] && failed[0].error) || 'save_failed');
                    }
                    return fetch(AJAX_URL, {method: 'POST', body: new URLSearchParams({
                        action: 'submit',
                        cmid: CMID,
                        sesskey: M.cfg.sesskey
                    })});
                })
                .then(function(r) {
                    return r.json();
                })
                .then(function(data) {
                    // eslint-disable-next-line promise/always-return
                    if (data.success) {
                        window.location.reload();
                    } else {
                        btn.disabled = false;
                        btn.textContent = IS_REANSWER ? 'Resubmit Workbook' : 'Submit Workbook';
                        Notification.alert('', data.error || 'Submission failed. Please try again.');
                    }
                })
                .catch(function() {
                    btn.disabled = false;
                    btn.textContent = IS_REANSWER ? 'Resubmit Workbook' : 'Submit Workbook';
                    Notification.alert('', 'Your answers could not be saved, so the workbook was not submitted. ' +
                        'Please check your connection and try again.');
                });
        });
    }

    return {
        /**
         * @param {int}  cmid        Course-module ID
         * @param {int}  wbid        Workbook instance ID
         * @param {bool} isSubmitted True when fully submitted (read-only mode)
         * @param {bool} isReanswer  True when student must re-answer flagged questions
         */
        init: function(cmid, wbid, isSubmitted, isReanswer) {
            CMID = cmid;
            WB_ID = wbid;
            IS_SUBMITTED = isSubmitted;
            IS_REANSWER = isReanswer || false;

            if (!IS_SUBMITTED || IS_REANSWER) {
                bindAutoSave();
                bindTableAutoSave();
                bindStructuredTableAutoSave();
                bindGroupMembers();
                bindSaveAll();
                bindSubmit();
            }
        }
    };
                });
