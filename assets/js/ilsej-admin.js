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
		const $need = $('#ilsej-need');
		// id: one number per run, so an answer that belongs to an earlier run is dropped.
		const run = { id: 0, on: false, ready: false, paused: false, busy: false, skipped: '', timer: 0 };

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

		function setRunning(on) {
			run.on = on;
			clearTimeout(run.timer);
			$('#ilsej-state').toggleClass('is-live', !on).text(on ? tr('stateIndexing', 'Indexing') : tr('stateReady', 'Ready'));
			$buttons.prop('hidden', !on);
			$ask.prop('hidden', true);
		}

		// Shows what is still missing, counted by Pinecone.
		function showIndex(indexed, total, title) {
			const done = Math.min(indexed, total);
			const missing = total - done;
			const others = Number($need.data('others')) || 0;
			$('#ilsej-status-text').text(formatPosts(done, total));
			$('#ilsej-status-bar').children().css('width', (total ? 100 * done / total : 0) + '%');
			$('#ilsej-need-title').text(title);
			$('#ilsej-need-index').prop('hidden', missing < 1);
			$('#ilsej-need-count').text(others + (missing > 0 ? 1 : 0));
			$need.prop('hidden', !others && missing < 1);
			$('#ilsej-again').prop('hidden', missing > 0);
		}

		function end() {
			setRunning(false);
			$('#ilsej-now').prop('hidden', false);
			$need.prop('hidden', !$need.find('li').not('[hidden]').length);
			// One way to start again has to show even when the count below gets no answer.
			$('#ilsej-again').prop('hidden', !$('#ilsej-need-index').prop('hidden'));
			post('ilsej_index_stats').done(function (resp) {
				if (run.on || !resp || !resp.success || !resp.data) { return; }
				if (null === resp.data.indexed) { // Pinecone gave no count, which is not the same as none.
					$('#ilsej-status-text').text(tr('notKnown', 'Not known'));
					return;
				}
				showIndex(resp.data.indexed, resp.data.total, resp.data.title);
			});
		}

		function fail(message) {
			$title.text(tr('stateIndexing', 'Indexing'));
			$note.text('');
			showError(message);
			end();
		}

		function next() {
			if (!run.on || !run.ready || run.paused || run.busy) { return; }
			const id = run.id;
			run.busy = true;
			post('ilsej_process_batch').always(function () {
				run.busy = false;
			}).done(function (data) {
				if (id !== run.id) { next(); return; } // Stopped while this batch was on its way.
				if (!data || data.success === false) {
					console.error(data);
					fail(tr('indexingError', 'Indexing stopped because of an error. The browser console has the details.'));
					return;
				}
				if (data.skipped) { run.skipped = data.error; }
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
				fail(tr('networkError', 'The connection to your site was lost. Check it, then start again.'));
			});
		}

		function setPaused(on) {
			run.paused = on;
			clearTimeout(run.timer);
			$pause.text(on ? tr('resume', 'Continue') : tr('pause', 'Pause'));
			$title.text(on ? tr('indexingPaused', 'Indexing is paused') : tr('indexingRunning', 'Indexing your posts'));
		}

		$start.on('click', function () {
			if (run.on) { return; }
			const id = ++run.id;
			run.ready = false;
			run.skipped = '';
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
					fail(tr('failedStartIndexing', 'Indexing did not start. Try again.'));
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
			$buttons.prop('hidden', true);
			$ask.prop('hidden', false);
			$('#ilsej-stop-no').trigger('focus');
		});

		$('#ilsej-stop-no').on('click', function () {
			$ask.prop('hidden', true);
			$buttons.prop('hidden', false);
			$pause.trigger('focus');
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
			if ($(this).find('.ilsej-saved').length) {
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
			$key.find('[data-ilsej-replace]').trigger('focus');
		});
	});

	// Opens the part the address names, or the one whose check just failed.
	$(function () {
		function open(name) {
			$('[data-ak-to-part]').filter(function () {
				return $(this).attr('data-ak-to-part') === name;
			}).trigger('click');
		}
		const $failed = $('[data-ak-part]').has('[aria-invalid="true"]').first();
		if (window.location.hash) {
			open(window.location.hash.slice(1));
		} else if ($failed.length && $('[data-ilsej-just-saved]').length) {
			open($failed.attr('data-ak-part'));
		}
		$(window).on('hashchange', function () {
			open(window.location.hash.slice(1));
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

	// Show the irreversible-deletion warning while "Delete data on uninstall" is ticked.
	$(function () {
		const $checkbox = $('#ilsej-delete_data_on_uninstall');
		const $warning = $('#ilsej-delete-warning');
		if (!$checkbox.length || !$warning.length) { return; }
		const syncWarning = function () {
			$warning.prop('hidden', !$checkbox.is(':checked'));
		};
		syncWarning();
		$checkbox.on('change', syncWarning);
	});
})(jQuery);
