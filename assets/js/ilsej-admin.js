(function ($) {
	const TEXT_DOMAIN = 'webgeeksmedia-ai-semantic-internal-links';

	function tr(key, fallback) {
		if (typeof wp !== 'undefined' && wp.i18n && typeof wp.i18n.__ === 'function') {
			const wpText = wp.i18n.__(fallback, TEXT_DOMAIN);
			if (wpText !== fallback) {
				return wpText;
			}
		}
		if (typeof ilsejAdmin !== 'undefined' && ilsejAdmin.i18n && ilsejAdmin.i18n[key]) {
			return ilsejAdmin.i18n[key];
		}
		return fallback;
	}

	function formatPosts(done, total) {
		return tr('postsIndexed', '%1$d of %2$d posts')
			.replace('%1$d', String(done))
			.replace('%2$d', String(total));
	}

	// ARTICLES INDEXING: runs the batches from this page.
	$(function () {
		const $start = $('.ilsej-start');
		if (!$start.length) { return; }

		const $run = $('#ilsej-run');
		const $title = $('#ilsej-run-title');
		const $note = $('#ilsej-run-note');
		const $error = $('#ilsej-run-error');
		const $pause = $('#ilsej-pause-indexing');
		const $buttons = $('#ilsej-run-buttons');
		const $ask = $('#ilsej-run-ask');
		const $leave = $('#ilsej-run-leave');
		let leaveTo = '';
		const $need = $('#ilsej-need');
		// id: one number per run, so an answer that belongs to an earlier run is dropped.
		const run = { id: 0, on: false, ready: false, paused: false, busy: false, skipped: '', timer: 0, failed: false, lost: 0 };
		// Seconds before a batch that got no answer is sent again.
		const waits = [5, 15, 30, 60];
		// What the page says while nothing runs: class and text, as the server worked them out.
		const $state = $('#ilsej-state');
		const cost = $('#ilsej-again-text').text();
		let idle = [$state.attr('class').replace('ak-state', '').trim(), $state.text()];

		function post(action) {
			return $.post(ilsejAdmin.ajaxUrl, { action: action, nonce: ilsejAdmin.nonce }, null, 'json');
		}

		function showError(message) {
			$error.text(message || '').prop('hidden', !message);
		}

		function showProgress(done, total, percent) {
			$('#ilsej-progress-text').text(formatPosts(done, total));
			$('#ilsej-progress').attr('aria-valuenow', Math.round(percent)).children().css('width', percent + '%');
		}

		function showState() {
			let state = idle;
			if (run.on) {
				state = run.paused ? ['is-wait', tr('statePaused', 'Paused')] : ['', tr('stateIndexing', 'Indexing')];
			} else if (run.failed && 'is-bad' !== idle[0]) { // The error below the title is still open.
				state = ['is-bad', tr('stateError', 'Indexing error')];
			}
			$state.attr('class', 'ak-state ' + state[0]).text(state[1]);
		}

		function setRunning(on) {
			run.on = on;
			clearTimeout(run.timer);
			showState();
			ask(null);
			$buttons.prop('hidden', !on);
		}

		// Shows one question of the run, or with null the buttons again.
		function ask($question) {
			$buttons.prop('hidden', null !== $question);
			$ask.prop('hidden', $question !== $ask);
			$leave.toggleClass('is-open', $question === $leave);
		}

		// One blue button, picked as render_needs() picks it: what stops indexing, else indexing itself, else the first line.
		function showMain() {
			const $open = $need.find('li').not('[hidden]');
			let $main = $open.filter('[data-ilsej-stops]').first();
			if (!$main.length) { $main = $open.filter('#ilsej-need-index'); }
			if (!$main.length) { $main = $open.first(); }
			$open.find('.button').removeClass('button-primary');
			$main.find('.button').addClass('button-primary');
		}

		function countNeeds() {
			const open = $need.find('li').not('[hidden]').length;
			$('#ilsej-need-count').text(open);
			$need.prop('hidden', !open);
			showMain();
		}

		// Shows what is still missing, counted by Pinecone.
		function showIndex(data) {
			const done = Math.min(data.indexed, data.total);
			const missing = data.total - done;
			$('#ilsej-status-text').text(formatPosts(done, data.total));
			$('#ilsej-status-bar').children().css('width', (data.total ? 100 * done / data.total : 0) + '%');
			$('#ilsej-need-title').text(data.title);
			$('#ilsej-need-text').text(data.text);
			$('#ilsej-again-text').text(data.again);
			$('#ilsej-need-index').prop('hidden', missing < 1);
			$('#ilsej-again').prop('hidden', missing > 0);
		}

		function end() {
			setRunning(false);
			$('#ilsej-now').prop('hidden', false);
			countNeeds();
			// One way to start again has to show even when the count below gets no answer.
			$('#ilsej-again').prop('hidden', !$('#ilsej-need-index').prop('hidden'));
			const id = run.id;
			// Without a count the one from before the run must not stand here as if it were new.
			function clearCount() {
				$('#ilsej-status-text').text(tr('notKnown', 'Not known'));
				$('#ilsej-status-bar').children().css('width', 0);
				$('#ilsej-need-index').prop('hidden', true);
				$('#ilsej-again').prop('hidden', false);
			}
			function unknown() {
				if (run.on || run.id !== id) { return; }
				if ('is-bad' !== idle[0]) { idle = ['is-wait', tr('notKnown', 'Not known')]; }
				clearCount();
				// Beside what indexing costs, which has to stay in sight.
				$('#ilsej-again-text').text(tr('countFailed', 'The number of indexed posts did not load. Load the page again to see it.') + ' ' + cost);
				countNeeds();
				showState();
			}
			post('ilsej_index_stats').fail(unknown).done(function (resp) {
				if (!resp || !resp.success || !resp.data) { unknown(); return; }
				if (run.on || run.id !== id) { return; }
				idle = resp.data.state;
				$('#ilsej-need-answer').prop('hidden', null !== resp.data.indexed);
				if (!resp.data.failed) { $('#ilsej-need-failed').prop('hidden', true); }
				if (null === resp.data.indexed) { // Pinecone gave no count, which is not the same as none.
					clearCount();
					$('#ilsej-again-text').text(resp.data.again);
				} else {
					showIndex(resp.data);
				}
				countNeeds();
				showState();
			});
		}

		function fail(message) {
			run.failed = true;
			$title.text(tr('stateIndexing', 'Indexing'));
			$note.text('');
			showError(message);
			end();
		}

		// Stops for now and keeps what is left to do, so that "Continue" goes on from here.
		function halt(message) {
			run.lost = 0;
			setPaused(true);
			showError(message);
		}

		function next() {
			if (!run.on || !run.ready || run.paused || run.busy) { return; }
			const id = run.id;
			run.busy = true;
			post('ilsej_process_batch').always(function () {
				run.busy = false;
			}).done(function (data) {
				if (id !== run.id) { next(); return; } // Stopped while this batch was on its way.
				run.lost = 0;
				if (!data || data.success === false) {
					console.error(data);
					fail(tr('indexingError', 'Indexing stopped because of an error. The browser console has the details.'));
					return;
				}
				if (data.lost) { // Not the same as done.
					fail(tr('queueLost', 'Indexing ended early, because the list of posts is gone. Another tab may have stopped the run. Start again.'));
					return;
				}
				if (data.halted) {
					halt(tr('serviceBusy', 'A service is busy, so indexing is paused. No post is lost. Continue in a few minutes.') + ' ' + (data.error || ''));
					return;
				}
				if (data.skipped) {
					run.skipped = data.error;
					run.failed = true;
				}
				showError(data.error || run.skipped);
				if (undefined !== data.total) { // Not sent when the queue is already empty.
					showProgress(data.processed, data.total, data.progress);
				}
				if (data.finished) {
					$title.text(run.skipped ? tr('indexingErrors', 'Indexing ended with errors') : tr('indexingComplete', 'Indexing is done'));
					$note.text(run.skipped
						? tr('postsSkipped', 'Some posts were skipped. Fix the error, then index all posts again.')
						: tr('countLag', 'Pinecone can take a minute to count the new posts.'));
					end();
					return;
				}
				run.timer = setTimeout(next, data.retry_after ? data.retry_after * 1000 : 1000);
			}).fail(function () {
				if (id !== run.id) { next(); return; }
				// The server keeps a batch until it is done, so nothing is left out.
				if (run.lost < waits.length) {
					const wait = waits[run.lost++];
					showError(tr('noAnswerWait', 'Your site did not answer. The same posts are sent again in %d seconds.').replace('%d', String(wait)));
					run.timer = setTimeout(next, wait * 1000);
					return;
				}
				halt(tr('networkError', 'The connection to your site was lost. Check it, then continue.'));
			});
		}

		function setPaused(on) {
			run.paused = on;
			showState();
			clearTimeout(run.timer);
			$pause.text(on ? tr('resume', 'Continue') : tr('pause', 'Pause'));
			$title.text(on ? tr('indexingPaused', 'Indexing is paused') : tr('indexingRunning', 'Indexing your posts'));
		}

		$start.on('click', function () {
			if (run.on) { return; }
			const id = ++run.id;
			run.ready = false;
			run.skipped = '';
			run.failed = false;
			run.lost = 0;
			setRunning(true);
			setPaused(false);
			showError('');
			$note.text(tr('keepOpen', 'Keep this page open. Posts are indexed in small batches, and indexing stops when you leave.'));
			$('#ilsej-progress-text').text('0');
			$('#ilsej-progress').attr('aria-valuenow', 0).children().css('width', 0);
			$run.prop('hidden', false);
			$('#ilsej-now, #ilsej-need, #ilsej-again').prop('hidden', true);
			$pause.trigger('focus');

			post('ilsej_start_indexing').done(function (resp) {
				if (id !== run.id) { return; }
				if (resp && resp.success) {
					run.ready = true;
					next();
				} else {
					fail(resp && typeof resp.data === 'string' && resp.data ? resp.data : tr('failedStartIndexing', 'Indexing did not start. Try again.'));
				}
			}).fail(function () {
				if (id !== run.id) { return; }
				fail(tr('failedStartIndexing', 'Indexing did not start. Try again.'));
			});
		});

		$pause.on('click', function () {
			setPaused(!run.paused);
			next();
		});

		$('#ilsej-stop-indexing').on('click', function () {
			ask($ask);
			$('#ilsej-stop-no').trigger('focus');
		});

		$('#ilsej-stop-no').on('click', function () {
			ask(null);
			$pause.trigger('focus');
		});

		// This page sends the batches, so leaving it ends the run. A link asks first.
		$(document).on('click', 'a[href]', function (e) {
			const here = window.location.href.split('#')[0];
			if (!run.on || e.isDefaultPrevented() || e.metaKey || e.ctrlKey || e.shiftKey || e.altKey
				|| (this.target && '_self' !== this.target) || !/^https?:$/.test(this.protocol) || this.href.split('#')[0] === here) {
				return;
			}
			e.preventDefault();
			leaveTo = this.href;
			ask($leave);
			$run[0].scrollIntoView({ block: 'center' });
			$('#ilsej-leave-no').trigger('focus');
		});

		$('#ilsej-leave-no').on('click', function () {
			ask(null);
			$pause.trigger('focus');
		});

		$('#ilsej-leave-yes').on('click', function () {
			run.id++;
			run.on = false;
			clearTimeout(run.timer);
			$leave.find('button').prop('disabled', true);
			post('ilsej_stop_indexing').always(function () {
				window.location.href = leaveTo;
			});
		});

		// Closing the tab or loading the page again: only the browser can ask.
		$(window).on('beforeunload', function () {
			return run.on ? tr('keepOpen', 'Keep this page open. Posts are indexed in small batches, and indexing stops when you leave.') : undefined;
		});

		$('#ilsej-stop-yes').on('click', function () {
			run.id++;
			run.on = false;
			clearTimeout(run.timer);
			$ask.find('button').prop('disabled', true);
			post('ilsej_stop_indexing').always(function () {
				$ask.find('button').prop('disabled', false);
			}).done(function (resp) {
				if (!resp || !resp.success) {
					fail(tr('failedStopIndexing', 'Indexing did not stop. Load the page again.'));
					return;
				}
				$run.prop('hidden', true);
				end();
				$start.filter(':visible').first().trigger('focus');
			}).fail(function () {
				fail(tr('failedStopIndexing', 'Indexing did not stop. Load the page again.'));
			});
		});
	});

	// SETTINGS: a saved key is folded. While it is, its input is off, so
	// nothing a browser fills in can replace the saved key.
	$(function () {
		function fold($key, on) {
			$key.find('.ilsej-saved').prop('hidden', !on);
			$key.find('.ilsej-new').toggleClass('is-folded', on)
				.find('textarea, input').prop('disabled', on);
		}

		// What is typed is hidden until the button shows it: dots in a line, a blur in the JSON box.
		function show($key, on) {
			$key.find('textarea').toggleClass('is-shown', on);
			$key.find('.ilsej-text').attr('type', on ? 'text' : 'password');
			$key.find('[data-ilsej-show]').attr('aria-pressed', on ? 'true' : 'false')
				.contents().first().replaceWith(document.createTextNode(on ? tr('hideKey', 'Hide what I typed') : tr('showKey', 'Show what I typed')));
		}

		$('[data-ilsej-show]').on('click', function () {
			show($(this).closest('.ilsej-key'), 'true' !== this.getAttribute('aria-pressed'));
		});

		// A key must not reach the browser's form history as plain text.
		$('.ilsej-key').closest('form').on('submit', function () {
			$('.ilsej-key').each(function () { show($(this), false); });
		});

		$('.ilsej-key').each(function () {
			if ($(this).find('.ilsej-saved').not('[hidden]').length) {
				fold($(this), true);
			}
		});

		$('[data-ilsej-replace]').on('click', function () {
			const $key = $(this).closest('.ilsej-key');
			fold($key, false);
			$key.find('.ilsej-new').find('textarea, input').first().trigger('focus');
		});

		$('[data-ilsej-keep]').on('click', function () {
			const $key = $(this).closest('.ilsej-key');
			$key.find('textarea, .ilsej-text').val('');
			show($key, false);
			$key.find('input[type="checkbox"]').prop('checked', false);
			fold($key, true);
			this.dispatchEvent(new Event('input', { bubbles: true })); // The Save bar listens to it.
			$key.find('[data-ilsej-replace]').trigger('focus');
		});

		// Shows what a check says about one field, as the page would after loading it again.
		function showResult(id, message) {
			const $field = $('#ilsej-' + id);
			const $error = $('#ilsej-' + id + '-error');
			const $key = $field.closest('.ilsej-key');
			const failedBefore = 'true' === $field.attr('aria-invalid');
			$error.prop('hidden', !message).find('[data-ilsej-why]').text(message);
			// The help below the field stays tied to it, with the error before it.
			const help = $field.closest('td').children('.description').attr('id') || '';
			$field.attr({ 'aria-invalid': message ? 'true' : null, 'aria-describedby': (message ? $error.attr('id') + ' ' + help : help).trim() || null });
			if (!$key.length || failedBefore === !!message) { return; }
			$key.find('[data-ilsej-keep]').prop('hidden', !!message);
			if (message) {
				fold($key, false);
			} else if (!$field.val() && !$key.find('input:checked').length && !$key[0].contains(document.activeElement)) {
				fold($key, true); // Nothing in it that would be lost.
			}
		}

		const $check = $('#ilsej-check-keys');
		const $checked = $('#ilsej-checked'); // Read out by a screen reader when it changes.

		function say(title, $content) {
			const $box = $('<div class="ak-box">').append($('<h2>').text(title), $content);
			if ($('[data-ak-changed]').not('[hidden]').length) {
				$box.append($('<p class="ilsej-unsaved">').text(tr('checkUnsaved', 'The form has changes that are not saved. They stay in the form, and only the saved keys are checked.')));
			}
			$checked.empty().append($box);
		}

		$check.on('click', function () {
			if ('true' === $check.attr('aria-busy')) { return; }
			// Not "disabled", which would take the keyboard away from the button.
			$check.attr({ 'aria-busy': 'true', 'aria-disabled': 'true' });
			say(tr('checkingKeys', 'Checking the saved keys'));

			function fail(message) {
				say(tr('checkSavedKeys', 'Check the saved keys'), $('<p class="ilsej-error">').append($('<span>').text(message)));
			}

			$.post(ilsejAdmin.ajaxUrl, { action: 'ilsej_check_keys', nonce: ilsejAdmin.check }, null, 'json').always(function () {
				$check.removeAttr('aria-busy aria-disabled');
			}).done(function (resp) {
				if (!resp || !resp.success) {
					fail((resp && resp.data) || tr('checkFailed', 'The check did not finish. Load the page again, then repeat it.'));
					return;
				}
				const data = resp.data;
				const $list = $('<ul class="ilsej-checks">');
				data.results.forEach(function (result) {
					$('<li>').append($('<b>').text(result[0]), ' ', $('<span class="ak-pill">').addClass(result[1]).text(result[2]), ' ', $('<span>').text(result[3])).appendTo($list);
				});
				say(tr('checkedKeys', 'Saved keys checked'), $list);
				$('#setting-error-ilsej_api_error').remove(); // It speaks of the check before this one.
				$('#ilsej-state').attr('class', 'ak-state ' + data.state[0]).text(data.state[1]);
				$('#ilsej-need').replaceWith(data.needs);
				Object.keys(data.fields).forEach(function (id) { showResult(id, data.fields[id]); });
				Object.keys(data.marks).forEach(function (part) {
					$('[data-ak-to-part="' + part + '"]').find('.ak-n').remove().end().append(data.marks[part]);
				});
			}).fail(function () {
				fail(tr('checkFailed', 'The check did not finish. Load the page again, then repeat it.'));
			});
		});
	});

	// Opens the part the address names, or the one whose check just failed.
	$(function () {
		function open(name) {
			$('[data-ak-to-part]').filter(function () {
				return $(this).attr('data-ak-to-part') === name;
			}).trigger('click');
		}
		// The address names a part, or a field in one: then the keyboard goes to the field.
		function follow() {
			const name = window.location.hash.slice(1);
			const field = document.getElementById(name);
			const part = field && field.closest('[data-ak-part]');
			if (!part) {
				open(name);
				return;
			}
			open(part.getAttribute('data-ak-part'));
			field.focus({ preventScroll: true });
			field.scrollIntoView({ block: 'center' });
		}
		const $failed = $('[data-ak-part]').has('[aria-invalid="true"]').first();
		if (window.location.hash) {
			follow();
		} else if ($failed.length && $('[data-ilsej-just-saved]').length) {
			open($failed.attr('data-ak-part'));
		}
		$(window).on('hashchange', follow);
		// Pressed a second time the address does not change, so there is no event.
		$(document).on('click', '.ak-need a', function (e) {
			if (this.href === window.location.href) {
				e.preventDefault();
				follow();
			}
		});
	});

	// Search in a list of categories or tags.
	$(function () {
		$('.ilsej-pick').each(function () {
			const $labels = $(this).find('label');
			const $empty = $(this).find('[data-ilsej-empty]');
			$(this).find('input[type="search"]').on('input', function (e) {
				e.stopPropagation(); // A search is not a change to save.
				const text = this.value.trim().toLowerCase();
				$labels.each(function () {
					this.hidden = this.textContent.toLowerCase().indexOf(text) < 0;
				});
				$empty.prop('hidden', $labels.not('[hidden]').length > 0);
			}).on('keydown', function (e) {
				if ('Enter' === e.key) { e.preventDefault(); } // Would save the form.
			});
		});
	});

	// JSON FILE LOADER - Reads file client-side without uploading to server
	$(function () {
		const $loadBtn = $('#ilsej-load-json-file');
		const $fileInput = $('#ilsej-json-file-input');
		const $textarea = $('#ilsej-gcp_json_key');
		const $error = $('#ilsej-json-error');

		if (!$loadBtn.length || !$fileInput.length || !$textarea.length) {
			return;
		}

		function showError(message) {
			$error.text(message).prop('hidden', !message);
		}

		$loadBtn.on('click', function () {
			$fileInput.trigger('click');
		});

		$fileInput.on('change', function (e) {
			const file = e.target.files[0];
			if (!file) { return; }
			showError('');

			if (!file.name.endsWith('.json') && file.type !== 'application/json') {
				showError(tr('selectValidJson', 'Choose a .json file.'));
				return;
			}

			const reader = new FileReader();
			reader.onload = function (event) {
				const content = event.target.result;
				try {
					JSON.parse(content);
				} catch (err) {
					showError(tr('invalidJsonFile', 'This file is not valid JSON: ') + err.message);
					return;
				}
				$textarea.val(content);
				$textarea[0].dispatchEvent(new Event('input', { bubbles: true })); // The Save bar listens for it.
			};
			reader.onerror = function () {
				showError(tr('errorReadingFile', 'The file could not be read. Try again.'));
			};
			reader.readAsText(file);

			// Reset file input so same file can be re-selected
			$fileInput.val('');
		});
	});

	// Says in words whether "Delete data on uninstall" is on, with the warning while it is.
	$(function () {
		const $checkbox = $('#ilsej-delete_data_on_uninstall');
		const $warning = $('#ilsej-delete-warning');
		if (!$checkbox.length || !$warning.length) { return; }
		const syncWarning = function () {
			$warning.prop('hidden', !$checkbox.is(':checked'));
			$('#ilsej-delete-off').prop('hidden', $checkbox.is(':checked'));
		};
		syncWarning();
		$checkbox.on('change', syncWarning);
	});
})(jQuery);
