(function ($) {
	const TEXT_DOMAIN = 'webgeeksmedia-ai-semantic-internal-links';
	const phrases = window.ilsejHighlight;

	function tr(key, fallback) {
		if (typeof wp !== 'undefined' && wp.i18n && typeof wp.i18n.__ === 'function') {
			const wpText = wp.i18n.__(fallback, TEXT_DOMAIN);
			if (wpText !== fallback) {
				return wpText;
			}
		}
		if (typeof ILSEJ !== 'undefined' && ILSEJ.i18n && ILSEJ.i18n[key]) {
			return ILSEJ.i18n[key];
		}
		return fallback;
	}

	// Text for a request the server answered with success: false. Its data is a
	// translated message, such as "No content provided".
	function failureMessage(resp) {
		return resp && typeof resp.data === 'string' && resp.data ? resp.data : tr('failedFetchSuggestions', 'Failed to fetch suggestions.');
	}

	// --- PERSISTENT FILTER STORAGE (survives page refreshes via localStorage) ---
	const FILTER_STORAGE_KEY = 'ilsej_filter_selections';
	function loadSavedFilters() {
		try { const s = localStorage.getItem(FILTER_STORAGE_KEY); return s ? JSON.parse(s) : {}; }
		catch { return {}; }
	}
	function saveFilterSelections(cats, tags, postTypes) {
		try { localStorage.setItem(FILTER_STORAGE_KEY, JSON.stringify({ selectedCats: cats, selectedTags: tags, selectedPostTypes: postTypes })); }
		catch { /* quota exceeded or private mode */ }
	}
	function isFilterChecked(savedArr, value) {
		if (!savedArr || savedArr.length === 0) { return true; } // No saved state = all checked.
		if (savedArr.indexOf('all') !== -1) { return true; }
		return value === 'all' ? false : savedArr.indexOf(value) !== -1;
	}

	// --- 1. CATEGORIES, TAGS AND POST TYPES ---
	window.ilsej_categories_list = [];
	window.ilsej_tags_list = [];
	window.ilsej_post_types_list = [];
	let filterRequest = null;

	// Loads the lists once, when the first window that shows them opens. The other window uses them too.
	window.ilsejLoadFilters = function (open) {
		if (filterRequest && 'pending' === filterRequest.state()) { return; } // The window opens when the answer is there.
		if (!filterRequest) {
			filterRequest = $.ajax({
				url: ILSEJ.ajaxUrl,
				method: 'POST',
				dataType: 'json',
				timeout: 15000,
				data: { action: 'ilsej_get_all_editor_filters', nonce: ILSEJ.nonce }
			}).done(function (resp) {
				if (resp && resp.success && resp.data) {
					window.ilsej_categories_list = resp.data.categories || [];
					window.ilsej_tags_list = resp.data.tags || [];
					window.ilsej_post_types_list = resp.data.post_types || [];
				}
			}).fail(function () {
				console.warn('ILSEJ: Failed to load editor filters.');
				filterRequest = null; // Tried again with the next window.
			});
			filterRequest.always(open);
			return;
		}
		open();
	};

	// --- HELPER FUNCTIONS ---
	function escapeHtml(str) {
		if (str === null || typeof str === 'undefined') return '';
		return String(str)
			.replace(/&/g, '&amp;')
			.replace(/</g, '&lt;')
			.replace(/>/g, '&gt;')
			.replace(/"/g, '&quot;')
			.replace(/'/g, '&#039;');
	}

	function sanitizeUrl(url) {
		if (!url || typeof url !== 'string') return '#';
		const trimmed = url.trim();
		if (!/^https?:\/\//i.test(trimmed) && trimmed.charAt(0) !== '/') return '#';
		// Parse the way the browser will, so '//host', '/\\host' and '/<tab>/host'
		// cannot pass as root-relative. Absolute links must be http(s); relative
		// ones must stay on this site.
		let parsed;
		try {
			parsed = new URL(trimmed, window.location.origin);
		} catch {
			return '#';
		}
		if (parsed.protocol !== 'http:' && parsed.protocol !== 'https:') return '#';
		if (!/^https?:\/\//i.test(trimmed) && parsed.origin !== window.location.origin) return '#';
		return parsed.href;
	}

	function formatDate(dateStr) {
		if (!dateStr) return '';
		const parsed = new Date(dateStr);
		return Number.isNaN(parsed.getTime()) ? '' : parsed.toLocaleDateString();
	}

	function unwrapHighlighted(editor) {
		const body = editor.getBody();
		const dom = editor.dom;
		const highlights = dom.select('span.ilsej-highlight', body);

		editor.undoManager.transact(function () {
			highlights.forEach(function (span) {
				dom.remove(span, true);
			});
		});

		editor.nodeChanged();
	}

	// Tells a screen reader what changed in the window.
	function say(message) {
		if (typeof wp !== 'undefined' && wp.a11y && wp.a11y.speak) { wp.a11y.speak(message); }
	}

	function decodeHTML(html) {
		if (!html) return html;
		const txt = document.createElement('textarea');
		txt.innerHTML = html;
		return txt.value;
	}

	let currentSuggestionsCache = [];
	// A scan is paid for, so a second one never starts beside it.
	let isRunning = false;

	// Highlights every phrase that is not a link yet, and notes on each whether it was found.
	function highlight(editor, items) {
		const body = editor.getBody();
		const before = body.innerHTML;
		let content = before;
		items.forEach(function (item) {
			if (item.applied) { return; }
			const marked = phrases.wrap(content, item.keyword, '<span class="ilsej-highlight" style="background-color: yellow;">', '</span>');
			item.missing = marked === null;
			if (marked !== null) { content = marked; }
		});
		if (content === before) { return; }

		const bookmark = editor.selection.getBookmark(2, true);
		const originalVisibility = body.style.visibility;
		body.style.visibility = 'hidden';
		editor.undoManager.transact(function () {
			editor.dom.setHTML(body, content);
		});
		body.style.visibility = originalVisibility;
		try { editor.selection.moveToBookmark(bookmark); } catch { /* Bookmark may be invalid after content change */ }
		editor.nodeChanged();
	}

	function sameText(a, b) {
		return a.replace(/\s+/g, ' ').trim().toLowerCase() === b.replace(/\s+/g, ' ').trim().toLowerCase();
	}

	// The highlight of a phrase that may become a link: HTML allows no link in a link.
	function findHighlight(editor, keyword) {
		return editor.dom.select('span.ilsej-highlight', editor.getBody()).filter(function (span) {
			return sameText(span.textContent, keyword) && !editor.dom.getParent(span, 'a,h1,h2,h3,h4,h5,h6') && !span.querySelector('a');
		})[0];
	}

	// --- 3. MAIN BULK SUGGESTION FUNCTION ---
	window.fetchIlsejSuggestions = function (editor) {
		window.ilsejLoadFilters(function () { openBulkWindow(editor); });
	};

	function openBulkWindow(editor) {
		const ageOptions = [{ text: tr('all', 'All'), value: 'all' }];
		const currentYear = new Date().getFullYear();
		for (let i = 1; i <= 5; i++) {
			const years = [];
			for (let j = 0; j <= i; j++) {
				years.push(currentYear - j);
			}
			ageOptions.push({ text: tr('upToYearsOld', 'Up to %d year(s) old').replace('%d', String(i)), value: years.join(',') });
		}

		const savedState = loadSavedFilters();

		const cats = window.ilsej_categories_list || [{ text: tr('all', 'All'), value: 'all' }];
		if (cats.length > 0 && cats[0].value !== 'all') {
			cats.unshift({ text: tr('all', 'All'), value: 'all' });
		}

		let catHtml = '<div id="ilsej-bulk-cat-container" role="group" aria-labelledby="ilsej-bulk-cat-label" style="max-height:120px; overflow-y:auto; border:1px solid #ccc; padding:8px; background:#fff;">';
		cats.forEach(function (c) {
			const chk = isFilterChecked(savedState.selectedCats, c.value) ? ' checked' : '';
			catHtml += '<label style="display:block; margin-bottom:4px; font-size:13px;">' +
                '<input type="checkbox" class="ilsej-bulk-cb" value="' + escapeHtml(c.value) + '"' + chk + '> ' +
                escapeHtml(c.text) +
                '</label>';
		});
		catHtml += '</div>';

		const postTypes = window.ilsej_post_types_list || [{ text: tr('all', 'All'), value: 'all' }];
		if (postTypes.length > 0 && postTypes[0].value !== 'all') {
			postTypes.unshift({ text: tr('all', 'All'), value: 'all' });
		}

		let postTypeHtml = '<div id="ilsej-bulk-posttype-container" role="group" aria-labelledby="ilsej-bulk-posttype-label" style="max-height:120px; overflow-y:auto; border:1px solid #ccc; padding:8px; background:#fff;">';
		postTypes.forEach(function (pt) {
			const chk = isFilterChecked(savedState.selectedPostTypes, pt.value) ? ' checked' : '';
			postTypeHtml += '<label style="display:block; margin-bottom:4px; font-size:13px;">' +
                '<input type="checkbox" class="ilsej-bulk-posttype-cb" value="' + escapeHtml(pt.value) + '"' + chk + '> ' +
                escapeHtml(pt.text) +
                '</label>';
		});
		postTypeHtml += '</div>';

		// Build tag filter HTML (conditionally)
		const showTagFilter = (typeof ILSEJ !== 'undefined' && ILSEJ.enableTagFilter);
		let tagHtml = '';
		if (showTagFilter) {
			const tagsList = window.ilsej_tags_list || [{ text: tr('all', 'All'), value: 'all' }];
			if (tagsList.length > 0 && tagsList[0].value !== 'all') {
				tagsList.unshift({ text: tr('all', 'All'), value: 'all' });
			}
			tagHtml = '<div id="ilsej-bulk-tag-container" role="group" aria-labelledby="ilsej-bulk-tag-label" style="max-height:120px; overflow-y:auto; border:1px solid #ccc; padding:8px; background:#fff;">';
			tagsList.forEach(function (t) {
				const chk = isFilterChecked(savedState.selectedTags, t.value) ? ' checked' : '';
				tagHtml += '<label style="display:block; margin-bottom:4px; font-size:13px;">' +
                    '<input type="checkbox" class="ilsej-bulk-tag-cb" value="' + escapeHtml(t.value) + '"' + chk + '> ' +
                    escapeHtml(t.text) +
                    '</label>';
			});
			tagHtml += '</div>';
		}

		// Build dynamic filter items based on enabled settings
		const showCatFilter = (typeof ILSEJ !== 'undefined' && ILSEJ.enableCategoryFilter);
		const filterItems = [];
		if (showCatFilter) {
			filterItems.push({
				type: 'container',
				html: '<div id="ilsej-bulk-cat-label" style="display:block; margin-bottom:5px; font-weight:bold; font-size:12px;">' + escapeHtml(tr('primaryCategoryFilter', 'Primary Category Filter')) + '</div>' + catHtml
			});
		}
		if (showTagFilter) {
			filterItems.push({
				type: 'container',
				html: '<div id="ilsej-bulk-tag-label" style="display:block; margin-bottom:5px; font-weight:bold; font-size:12px;">' + escapeHtml(tr('tagsFilter', 'Tags Filter')) + '</div>' + tagHtml
			});
		}
		filterItems.push({
			type: 'container',
			html: '<div id="ilsej-bulk-posttype-label" style="display:block; margin-bottom:5px; font-weight:bold; font-size:12px;">' + escapeHtml(tr('postTypeFilter', 'Post Type Filter')) + '</div>' + postTypeHtml
		});
		filterItems.push({
			type: 'container',
			items: [
				{ type: 'label', text: tr('articleAgeFilterColon', 'Article Age Filter:'), style: 'font-weight:bold; font-size:12px; margin-bottom:5px; display:block;' },
				{ type: 'listbox', name: 'iage', id: 'article_age', values: ageOptions, style: 'min-width: 150px;' }
			]
		});

		const win = editor.windowManager.open({
			title: tr('internalLinkSuggest', 'Internal Link Suggestions'),
			width: 850,
			height: 600,
			buttons: [{ text: tr('close', 'Close'), onclick: function () { win.close(); } }],
			body: [
				{
					type: 'panel',
					layout: 'grid',
					columns: filterItems.length,
					spacing: 20,
					items: filterItems
				},
				{
					type: 'button',
					text: tr('runBulkSuggestions', 'Run Bulk Suggestions'),
					minWidth: 150,
					style: 'margin-top: 15px;',
					onclick: function () {
						runBulkAnalysis(editor, win);
					}
				},
				{
					type: 'container',
					html: '<div id="ilsej-results-area" style="margin-top:15px; height:400px; overflow-y:auto; border-top:1px solid #eee; padding:10px 0 100px 0;"></div>'
				}
			],
			onopen: function () { $('#mce-modal-block').remove(); },
			onclose: function () { unwrapHighlighted(editor); },
			onsubmit: function () { unwrapHighlighted(editor); }
		});

		setTimeout(function () {
			jQuery('.ilsej-bulk-cb').on('change', function () {
				const $this = jQuery(this);
				if ($this.val() === 'all') {
					jQuery('.ilsej-bulk-cb').not(this).prop('checked', $this.is(':checked'));
				} else if (!$this.is(':checked')) {
					jQuery('.ilsej-bulk-cb[value="all"]').prop('checked', false);
				} else {
					const allChecked = jQuery('.ilsej-bulk-cb').not('[value="all"]').length === jQuery('.ilsej-bulk-cb:checked').not('[value="all"]').length;
					if (allChecked) { jQuery('.ilsej-bulk-cb[value="all"]').prop('checked', true); }
				}
			});
			jQuery('.ilsej-bulk-tag-cb').on('change', function () {
				const $this = jQuery(this);
				if ($this.val() === 'all') {
					jQuery('.ilsej-bulk-tag-cb').not(this).prop('checked', $this.is(':checked'));
				} else if (!$this.is(':checked')) {
					jQuery('.ilsej-bulk-tag-cb[value="all"]').prop('checked', false);
				} else {
					const allChecked = jQuery('.ilsej-bulk-tag-cb').not('[value="all"]').length === jQuery('.ilsej-bulk-tag-cb:checked').not('[value="all"]').length;
					if (allChecked) { jQuery('.ilsej-bulk-tag-cb[value="all"]').prop('checked', true); }
				}
			});
			jQuery('.ilsej-bulk-posttype-cb').on('change', function () {
				const $this = jQuery(this);
				if ($this.val() === 'all') {
					jQuery('.ilsej-bulk-posttype-cb').not(this).prop('checked', $this.is(':checked'));
				} else if (!$this.is(':checked')) {
					jQuery('.ilsej-bulk-posttype-cb[value="all"]').prop('checked', false);
				} else {
					const allChecked = jQuery('.ilsej-bulk-posttype-cb').not('[value="all"]').length === jQuery('.ilsej-bulk-posttype-cb:checked').not('[value="all"]').length;
					if (allChecked) { jQuery('.ilsej-bulk-posttype-cb[value="all"]').prop('checked', true); }
				}
			});

			// Persist filter state to localStorage on any checkbox change.
			jQuery('.ilsej-bulk-cb, .ilsej-bulk-tag-cb, .ilsej-bulk-posttype-cb').on('change', function () {
				const cVals = []; jQuery('.ilsej-bulk-cb:checked').each(function () { cVals.push(jQuery(this).val()); });
				const tVals = []; jQuery('.ilsej-bulk-tag-cb:checked').each(function () { tVals.push(jQuery(this).val()); });
				const pVals = []; jQuery('.ilsej-bulk-posttype-cb:checked').each(function () { pVals.push(jQuery(this).val()); });
				saveFilterSelections(cVals.length ? cVals : ['all'], tVals.length ? tVals : ['all'], pVals.length ? pVals : ['all']);
			});
		}, 300);
	}

	function showMessage(message, color) {
		$('#ilsej-results-area').html('<div style="padding:20px; text-align:center; color:' + (color || '#595959') + ';">' + escapeHtml(message) + '</div>');
	}

	function runBulkAnalysis(editor, win) {
		if (isRunning) {
			const wait = tr('scanRunning', 'A scan is still running. Its result shows here when it is done.');
			if ($('#ilsej-results-area').is(':empty')) { showMessage(wait); }
			say(wait);
			return;
		}
		isRunning = true;
		showMessage(tr('analyzingContent', 'Analyzing content and retrieving suggestions...'));
		say(tr('analyzingContent', 'Analyzing content and retrieving suggestions...'));

		let selectedCats = [];
		jQuery('#ilsej-bulk-cat-container .ilsej-bulk-cb:checked').each(function () { selectedCats.push(jQuery(this).val()); });
		if (selectedCats.indexOf('all') !== -1 || selectedCats.length === 0) { selectedCats = []; }

		let selectedTags = [];
		jQuery('#ilsej-bulk-tag-container .ilsej-bulk-tag-cb:checked').each(function () { selectedTags.push(jQuery(this).val()); });
		if (selectedTags.indexOf('all') !== -1 || selectedTags.length === 0) { selectedTags = []; }

		let selectedPostTypes = [];
		jQuery('#ilsej-bulk-posttype-container .ilsej-bulk-posttype-cb:checked').each(function () { selectedPostTypes.push(jQuery(this).val()); });
		if (selectedPostTypes.indexOf('all') !== -1 || selectedPostTypes.length === 0) { selectedPostTypes = []; }

		const rawAge = win.toJSON().iage;
		const finalAgeArray = (rawAge && typeof rawAge === 'string' && rawAge !== 'all') ? rawAge.split(',') : [];

		unwrapHighlighted(editor);
		const cleanContent = editor.getContent({ format: 'raw' });

		$.post(ILSEJ.ajaxUrl, {
			action: 'ilsej_get_suggestions',
			nonce: ILSEJ.nonce,
			content: cleanContent,
			post_id: ILSEJ.postId || 0,
			// One field: PHP drops what comes after the first 1,000 fields of a form.
			filters: JSON.stringify({ category: selectedCats, tags: selectedTags, post_type: selectedPostTypes, publish_year: finalAgeArray })
		}, function (resp) {
			isRunning = false;
			const $results = $('#ilsej-results-area');
			if (!$results.length) { return; } // The window was closed, so nothing would remove the highlights.
			if (!resp || !resp.success) {
				showMessage(failureMessage(resp), '#b32d2e');
				say(failureMessage(resp));
				$('#ilsej-bulk-toggles').hide();
				return;
			}
			if (!resp.data || !resp.data.suggestions || resp.data.suggestions.length === 0) {
				showMessage(tr('noSuggestionsFiltered', 'No suggestions found for these filters.'));
				say(tr('noSuggestionsFiltered', 'No suggestions found for these filters.'));
				$('#ilsej-bulk-toggles').hide();
				return;
			}

			const suggestions = resp.data.suggestions;
			const perf = resp.data.perf;
			currentSuggestionsCache = suggestions;
			let listHtml = '';
			highlight(editor, suggestions);

			suggestions.forEach(function (item, index) {
				const meta = item.api.metadata || {};
				const title = decodeHTML(meta.title || tr('noTitle', 'No Title'));
				const url = sanitizeUrl(meta.url);
				const date = formatDate(meta.publish_date);
				const score = item.api.score ? item.api.score.toFixed(3) : '0';

				listHtml +=
                    '<div class="ilsej-row" style="display:flex; border-bottom:1px solid #f0f0f0; padding:15px 0;">' +
                    '<div style="width:30%; padding-right:10px; color:#333;">' +
                    '<button type="button" class="ilsej-scroll-trigger" data-keyword="' + escapeHtml(item.keyword) + '" data-url="' + escapeHtml(url) + '" style="font-weight:bold; cursor:pointer; color:#0073aa; display:flex; align-items:center; background:none; border:0; padding:0; font-size:inherit; text-align:left;" title="' + escapeHtml(tr('clickToFind', 'Click to find in editor')) + '">' +
                    '<span style="margin-right:5px;">' + (index + 1) + '.</span>' +
                    '<span style="margin-right:5px;" aria-hidden="true">📍</span>' +
                    '<span style="text-decoration:underline; text-decoration-style:dotted; text-wrap: auto; white-space: normal;">' + escapeHtml(item.keyword) + '</span>' +
                    '</button>' +
                    '<div style="font-weight:normal; font-size:11px; color:#595959; margin-top:3px;text-wrap: auto;" title="' + escapeHtml(tr('contextEmbeddingTitle', 'An embedding was generated from the context text for the suggested phrase.')) + '">' + escapeHtml(item.context || '') + '</div>' +
                    '</div>' +
                    '<div style="width:45%; padding-right:10px;">' +
                    '<a href="' + escapeHtml(url) + '" target="_blank" rel="noopener noreferrer" style="font-weight:600; text-decoration:none; color:#0073aa;text-wrap: auto;">' + escapeHtml(title) + '</a>' +
                    '<div style="font-size:11px; color:#555; margin-top:3px;">' + escapeHtml(meta.category) + ' | ' + escapeHtml(date) + ' | ' + escapeHtml(tr('relevanceScore', 'Relevance Score: %s').replace('%s', score)) + '</div>' +
                    '</div>' +
                    '<div style="width:25%; display:flex; flex-wrap:wrap; gap:5px; align-items: flex-start; justify-content: flex-end;">' +
                    '<button type="button" class="ilsej-apply-btn" data-url="' + escapeHtml(url) + '" data-index="' + index + '" aria-label="' + escapeHtml(tr('apply', 'Apply') + ': ' + item.keyword) + '" style="cursor:pointer; background:#0073aa; color:#fff; border:none; padding:6px 10px; border-radius:3px; white-space: nowrap;">' + escapeHtml(tr('apply', 'Apply')) + '</button>' +
                    '<button type="button" class="ilsej-copy-btn" data-url="' + escapeHtml(url) + '" aria-label="' + escapeHtml(tr('copyUrl', 'Copy URL') + ': ' + item.keyword) + '" style="cursor:pointer; background:#fff; border:1px solid #ccc; color:#555; padding:6px 10px; border-radius:3px; white-space: nowrap;">' + escapeHtml(tr('copyUrl', 'Copy URL')) + '</button>' +
                    '<div class="ilsej-not-found" style="width:100%; font-size:12px; white-space:normal;' + (item.missing ? '' : ' display:none;') + '">' + escapeHtml(tr('notPlainText', 'Not found as plain text in a paragraph or list. Use Copy URL.')) + '</div>' +
                    '</div>' +
                    '</div>';
			});

			// Add a spacer at the end to prevent footer overlap
			listHtml += '<div style="height:80px; width:100%;"></div>';

			// Add toggle buttons above the results if not present
			if (!$('#ilsej-bulk-toggles').length) {
				$('<div id="ilsej-bulk-toggles" style="margin-bottom:10px; display:flex; gap:10px;">' +
                    '<button type="button" id="ilsej-clear-all" style="flex:1; cursor:pointer; background:#fff; border:1px solid #ccc; padding:6px; border-radius:3px;">' + escapeHtml(tr('clearHighlights', 'Clear Highlights')) + '</button>' +
                    '<button type="button" id="ilsej-restore-all" style="flex:1; cursor:pointer; background:#0073aa; color:#fff; border:none; padding:6px; border-radius:3px; display:none;">' + escapeHtml(tr('restoreHighlights', 'Restore Highlights')) + '</button>' +
                    '</div>').insertBefore($results);
			}
			$results.html(listHtml);
			say(tr('foundMatches', 'Found %d matches.').replace('%d', String(suggestions.filter(function (item) { return !item.missing; }).length)));

			if (perf) {
				const perfHtml = '<div style="font-size:10px; color:#595959; margin-top:15px; border-top:1px solid #eee; padding-top:8px; line-height:1.4;">' +
                    '<div style="font-weight:600; margin-bottom:3px; text-transform:uppercase;">' + escapeHtml(tr('perfScanDetails', 'Performance Scan Details')) + '</div>' +
                    (perf.extraction_provider ? 'Extraction (' + escapeHtml(perf.extraction_provider) + '): ' + escapeHtml(parseFloat(perf.extraction_time).toFixed(3)) + 's | ' : '') +
                    'Vertex AI: ' + escapeHtml(parseFloat(perf.vertex_time).toFixed(3)) + 's (' + escapeHtml(perf.vertex_method) + ') | ' +
                    'Pinecone: ' + escapeHtml(parseFloat(perf.pinecone_time).toFixed(3)) + 's (' + escapeHtml(perf.pinecone_calls) + ' ' + escapeHtml(tr('callsUnit', 'calls')) + ')' +
                    '</div>';
				$results.append(perfHtml);
			}

			$('#ilsej-bulk-toggles').show();
			$('#ilsej-clear-all').show();
			$('#ilsej-restore-all').hide();

			$('#ilsej-clear-all').off('click').on('click', function () {
				unwrapHighlighted(editor);
				$(this).hide();
				$('#ilsej-restore-all').show();
			});

			$('#ilsej-restore-all').off('click').on('click', function () {
				highlight(editor, currentSuggestionsCache);
				$(this).hide();
				$('#ilsej-clear-all').show();
			});

			$results.find('.ilsej-scroll-trigger').on('click', function () {
				const keyword = $(this).data('keyword');
				const linkUrl = $(this).data('url');
				let target = null;

				// First, look for an already-applied link matching this keyword + URL.
				if (linkUrl) {
					const links = editor.dom.select('a', editor.getBody());
					for (let j = 0; j < links.length; j++) {
						if (links[j].getAttribute('href') === linkUrl && (links[j].innerText || '').trim().toLowerCase() === keyword.trim().toLowerCase()) { target = links[j]; break; }
					}
				}

				// Fall back to the first highlighted span (case-insensitive to match highlight regex).
				if (!target) {
					const spans = editor.dom.select('span.ilsej-highlight', editor.getBody());
					const kwLower = keyword.trim().toLowerCase();
					for (let i = 0; i < spans.length; i++) {
						if (spans[i].innerText.trim().toLowerCase() === kwLower) { target = spans[i]; break; }
					}
				}

				if (target) {
					target.scrollIntoView({ behavior: 'smooth', block: 'center', inline: 'nearest' });
					editor.dom.setStyle(target, 'outline', '3px solid red');
					setTimeout(function () { editor.dom.setStyle(target, 'outline', 'none'); }, 2000);
				}
			});

			$results.find('.ilsej-apply-btn').on('click', function () {
				const btn = $(this);
				const url = sanitizeUrl(btn.data('url'));
				const item = suggestions[btn.data('index')];
				if (url === '#' || item.applied) {
					return;
				}
				editor.undoManager.transact(function () {
					// Without a highlight the phrase is looked up again: the text may have changed since.
					if (!findHighlight(editor, item.keyword)) { highlight(editor, [item]); }
					const span = findHighlight(editor, item.keyword);
					if (span) {
						const link = editor.dom.create('a', { href: url, target: '_blank', rel: 'noopener noreferrer' });
						while (span.firstChild) {
							link.appendChild(span.firstChild);
						}
						editor.dom.replace(link, span);
						item.applied = true;
					}
				});
				const $row = btn.closest('.ilsej-row');
				$row.find('.ilsej-not-found').toggle(!item.applied);
				if (item.applied) {
					editor.nodeChanged();
					// Not "disabled", which would take the keyboard away from the button.
					btn.text(tr('applied', 'Applied')).css('background', '#2c7a35').attr({ 'aria-disabled': 'true', 'aria-label': tr('applied', 'Applied') + ': ' + item.keyword });
					$row.css('background', '#f6f7f7');
				}
				say(item.applied ? tr('applied', 'Applied') : tr('notPlainText', 'Not found as plain text in a paragraph or list. Use Copy URL.'));
			});

			$results.find('.ilsej-copy-btn').on('click', function () {
				const url = $(this).data('url');
				const $btn = $(this);
				if (navigator.clipboard && navigator.clipboard.writeText) {
					navigator.clipboard.writeText(url).then(function () {
						say(tr('copied', 'Copied!')); $btn.text(tr('copied', 'Copied!')); setTimeout(function () { $btn.text(tr('copyUrl', 'Copy URL')); }, 1500);
					});
				} else {
					const $temp = $('<input>'); $('body').append($temp); $temp.val(url).select(); document.execCommand('copy'); $temp.remove();
					say(tr('copied', 'Copied!')); $btn.text(tr('copied', 'Copied!')); setTimeout(function () { $btn.text(tr('copyUrl', 'Copy URL')); }, 1500);
				}
			});

		}, 'json').fail(function () {
			isRunning = false;
			showMessage(tr('networkError', 'Network error — please try again.'), '#b32d2e');
			say(tr('networkError', 'Network error — please try again.'));
		});
	}

})(jQuery);
