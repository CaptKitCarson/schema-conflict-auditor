/* Schema Conflict Auditor — admin scan runner
 * Iterates the URL list sequentially, rendering each result as it lands. */
(function ($) {
	'use strict';

	var SOURCE_LABELS = {
		yoast:       'Yoast SEO',
		rankmath:    'Rank Math',
		aioseo:      'All in One SEO',
		seopress:    'SEOPress',
		woocommerce: 'WooCommerce',
		'schema-pro': 'Schema Pro',
		jetpack:     'Jetpack',
		theme:       'Theme',
		unknown:     'Unknown'
	};

	function esc(s) {
		return String(s == null ? '' : s)
			.replace(/&/g, '&amp;')
			.replace(/</g, '&lt;')
			.replace(/>/g, '&gt;')
			.replace(/"/g, '&quot;')
			.replace(/'/g, '&#39;');
	}

	function pathOf(url) {
		try {
			var u = new URL(url);
			return u.pathname + (u.search || '');
		} catch (e) {
			return url;
		}
	}

	function highestSeverity(conflicts) {
		var rank = { error: 3, warning: 2, info: 1 };
		var best = 0;
		var best_key = null;
		conflicts.forEach(function (c) {
			var r = rank[c.severity] || 0;
			if (r > best) { best = r; best_key = c.severity; }
		});
		return best_key;
	}

	function renderRow(row) {
		var sev = row.ok ? highestSeverity(row.conflicts) : 'error';
		var badge;
		if (!row.ok) {
			badge = '<span class="sca-badge error">' + esc(SCA.strings.error) + '</span>';
		} else if (sev === 'error') {
			badge = '<span class="sca-badge error">Errors: ' + row.conflicts.filter(function(c){return c.severity==='error';}).length + '</span>';
		} else if (sev === 'warning') {
			badge = '<span class="sca-badge warning">Warnings: ' + row.conflicts.filter(function(c){return c.severity==='warning';}).length + '</span>';
		} else if (row.conflicts.length > 0) {
			badge = '<span class="sca-badge info">Info: ' + row.conflicts.length + '</span>';
		} else {
			badge = '<span class="sca-badge clean">' + esc(SCA.strings.clean) + '</span>';
		}

		var count = row.ok
			? row.blocks_count + ' ' + esc(SCA.strings.blocks) + ' · ' + row.entities_count + ' ' + esc(SCA.strings.entities)
			: '';

		var head = '<div class="sca-url-head">'
			+ '<span class="chevron">▶</span>'
			+ '<span class="sca-url-path" title="' + esc(row.url) + '">' + esc(pathOf(row.url)) + '</span>'
			+ '<span class="sca-count">' + count + '</span>'
			+ badge
			+ '</div>';

		var body;
		if (!row.ok) {
			body = '<div class="sca-url-body"><div class="sca-error-msg">' + esc(row.error || 'Fetch failed.') + '</div></div>';
		} else {
			var sources = '';
			Object.keys(row.sources || {}).forEach(function (k) {
				sources += '<span class="sca-source">' + esc(SOURCE_LABELS[k] || k) + ' <span class="sca-source-count">×' + row.sources[k] + '</span></span>';
			});
			var conflicts = '';
			if (row.conflicts.length === 0) {
				conflicts = '<div class="sca-clean">✓ ' + esc(SCA.strings.no_conflicts) + '</div>';
			} else {
				row.conflicts.forEach(function (c) {
					var affected = (c.affected || []).join('\n');
					var srcs = (c.sources || []).map(function (s) { return SOURCE_LABELS[s] || s; }).filter(Boolean);
					conflicts += '<div class="sca-conflict severity-' + esc(c.severity) + '">'
						+ '<div class="sca-conflict-head">'
						+ '<span class="sca-badge ' + esc(c.severity) + '">' + esc(c.severity) + '</span>'
						+ '<span class="sca-conflict-code">' + esc(c.code) + '</span>'
						+ '</div>'
						+ '<p class="sca-conflict-msg">' + esc(c.message) + '</p>'
						+ (srcs.length ? '<div class="sca-sources">Emitted by: ' + srcs.map(function (l) { return '<span class="sca-source">' + esc(l) + '</span>'; }).join('') + '</div>' : '')
						+ (affected ? '<pre class="sca-conflict-affected">' + esc(affected) + '</pre>' : '')
						+ '</div>';
				});
			}
			var mergeAction = '';
			if (row.conflicts.length > 0) {
				var mergeCls = SCA.isPro ? 'sca-btn-merge' : 'sca-btn-merge pro-locked';
				mergeAction = '<div class="sca-conflict-actions">'
					+ '<button type="button" class="' + mergeCls + '" data-url="' + esc(row.url) + '">'
					+ esc(SCA.strings.merge)
					+ '</button>'
					+ (!SCA.isPro ? '<span class="sca-count" style="align-self:center;">Pro · <a href="' + esc(SCA.proUrl) + '" target="_blank" rel="noopener">upgrade</a></span>' : '')
					+ '</div>';
			}
			body = '<div class="sca-url-body">'
				+ (sources ? '<div class="sca-sources"><strong>Sources on this page:</strong>' + sources + '</div>' : '')
				+ mergeAction
				+ conflicts
				+ '</div>';
		}

		return '<div class="sca-url-row">' + head + body + '</div>';
	}

	function renderSummary(rows) {
		var errors = 0, warnings = 0, clean = 0;
		rows.forEach(function (r) {
			if (!r.ok) { errors++; return; }
			var hasError = r.conflicts.some(function (c) { return c.severity === 'error'; });
			var hasWarn  = r.conflicts.some(function (c) { return c.severity === 'warning'; });
			if (hasError) errors++;
			else if (hasWarn) warnings++;
			else clean++;
		});
		return '<div class="sca-report-summary">'
			+ '<div class="sca-stat errors"><span class="sca-stat-value">' + errors + '</span><span class="sca-stat-label">URLs w/ errors</span></div>'
			+ '<div class="sca-stat warnings"><span class="sca-stat-value">' + warnings + '</span><span class="sca-stat-label">URLs w/ warnings</span></div>'
			+ '<div class="sca-stat clean"><span class="sca-stat-value">' + clean + '</span><span class="sca-stat-label">URLs clean</span></div>'
			+ '</div>';
	}

	$(function () {
		var $btn    = $('#sca-run-audit');
		var $report = $('#sca-report');

		$btn.on('click', function () {
			$btn.prop('disabled', true).text(SCA.strings.scanning);
			$report.html('<div class="sca-progress"><div class="sca-progress-bar"></div></div>');

			$.post(SCA.ajaxUrl, {
				action: 'sca_run_audit',
				nonce:  SCA.nonce
			}).done(function (res) {
				if (!res || !res.success) {
					$report.html('<div class="sca-error-msg">' + esc((res && res.data && res.data.message) || 'Audit init failed.') + '</div>');
					$btn.prop('disabled', false).text('Run Audit');
					return;
				}
				var urls = res.data.urls || [];
				if (urls.length === 0) {
					$report.html('<div class="sca-clean">No URLs to scan. Check your settings.</div>');
					$btn.prop('disabled', false).text('Run Audit');
					return;
				}

				var rows = [];
				var $rowsWrap = $('<div class="sca-rows"></div>');
				var $summary  = $('<div class="sca-summary-slot"></div>');
				$report.append($summary).append($rowsWrap);

				var i = 0;
				function next() {
					if (i >= urls.length) {
						$summary.html(renderSummary(rows));
						$report.find('.sca-progress-bar').css('width', '100%');
						$btn.prop('disabled', false).text('Run Audit');
						setTimeout(function(){ $report.find('.sca-progress').remove(); }, 400);
						return;
					}
					var url = urls[i];
					$.post(SCA.ajaxUrl, {
						action: 'sca_audit_url',
						nonce:  SCA.nonce,
						url:    url
					}).done(function (r) {
						if (r && r.success) {
							rows.push(r.data.row);
							$rowsWrap.append(renderRow(r.data.row));
						} else {
							var errRow = { url: url, ok: false, error: (r && r.data && r.data.message) || 'Failed', blocks_count: 0, entities_count: 0, conflicts: [], sources: {} };
							rows.push(errRow);
							$rowsWrap.append(renderRow(errRow));
						}
					}).fail(function () {
						var errRow = { url: url, ok: false, error: 'Request failed', blocks_count: 0, entities_count: 0, conflicts: [], sources: {} };
						rows.push(errRow);
						$rowsWrap.append(renderRow(errRow));
					}).always(function () {
						i++;
						$report.find('.sca-progress-bar').css('width', ((i / urls.length) * 100) + '%');
						next();
					});
				}
				next();
			}).fail(function () {
				$report.html('<div class="sca-error-msg">Request failed.</div>');
				$btn.prop('disabled', false).text('Run Audit');
			});
		});

		// Expand/collapse rows.
		$report.on('click', '.sca-url-head', function () {
			$(this).closest('.sca-url-row').toggleClass('open');
		});

		// Merge button — Pro feature.
		$report.on('click', '.sca-btn-merge', function () {
			var $btn = $(this);
			var $body = $btn.closest('.sca-url-body');
			var url = $btn.data('url');

			if (!SCA.isPro) {
				alert(SCA.strings.merge_pro || 'Auto-merger is a Pro feature.');
				window.open(SCA.proUrl, '_blank', 'noopener');
				return;
			}

			$btn.prop('disabled', true).text(SCA.strings.merging);
			$body.find('.sca-merged').remove();

			$.post(SCA.ajaxUrl, {
				action: 'sca_merge_url',
				nonce:  SCA.nonce,
				url:    url
			}).done(function (r) {
				$btn.prop('disabled', false).text(SCA.strings.merge);
				if (r && r.success) {
					var d = r.data;
					var notes = '';
					if (d.notes && d.notes.length) {
						notes = '<div class="sca-merged-notes"><strong>Merge notes:</strong><ul>'
							+ d.notes.map(function (n) { return '<li>' + esc(n) + '</li>'; }).join('')
							+ '</ul></div>';
					}
					var html = '<div class="sca-merged">'
						+ '<div class="sca-merged-head">'
						+ '<span>merged @graph · ' + d.discarded_count + ' entities collapsed</span>'
						+ '<div class="sca-merged-actions">'
						+ '<button type="button" class="sca-merged-copy">' + esc(SCA.strings.copy) + '</button>'
						+ '<button type="button" class="sca-merged-dl">' + esc(SCA.strings.download) + '</button>'
						+ '</div>'
						+ '</div>'
						+ '<pre>' + esc(d.script_block) + '</pre>'
						+ notes
						+ '</div>';
					$body.append(html);
					var $wrap = $body.find('.sca-merged').last();
					$wrap.data('script', d.script_block);
					$wrap.data('json', d.merged_json);
					$wrap.data('url', url);
				} else {
					var msg = (r && r.data && r.data.message) ? r.data.message : 'Merge failed.';
					$body.append('<div class="sca-error-msg" style="margin-top:12px;">' + esc(msg) + '</div>');
				}
			}).fail(function () {
				$btn.prop('disabled', false).text(SCA.strings.merge);
				$body.append('<div class="sca-error-msg" style="margin-top:12px;">Request failed.</div>');
			});
		});

		// Copy merged block.
		$report.on('click', '.sca-merged-copy', function () {
			var $btn = $(this);
			var $wrap = $btn.closest('.sca-merged');
			var text = $wrap.data('script') || '';
			var done = function () {
				var orig = $btn.text();
				$btn.text(SCA.strings.copied);
				setTimeout(function () { $btn.text(orig); }, 1500);
			};
			if (navigator.clipboard && navigator.clipboard.writeText) {
				navigator.clipboard.writeText(text).then(done).catch(fallback);
			} else {
				fallback();
			}
			function fallback() {
				var ta = document.createElement('textarea');
				ta.value = text;
				document.body.appendChild(ta);
				ta.select();
				try { document.execCommand('copy'); } catch (e) { }
				document.body.removeChild(ta);
				done();
			}
		});

		// Download merged block as .json.
		$report.on('click', '.sca-merged-dl', function () {
			var $wrap = $(this).closest('.sca-merged');
			var json = $wrap.data('json') || '';
			var url = $wrap.data('url') || 'schema';
			var name = 'merged-schema-' + url.replace(/^https?:\/\//, '').replace(/[^a-z0-9]+/gi, '-').substring(0, 40) + '.json';
			var blob = new Blob([json], { type: 'application/json' });
			var link = document.createElement('a');
			link.href = URL.createObjectURL(blob);
			link.download = name;
			document.body.appendChild(link);
			link.click();
			setTimeout(function () {
				URL.revokeObjectURL(link.href);
				document.body.removeChild(link);
			}, 100);
		});

		// License activate/deactivate handlers.
		$(document).on('submit', '#sca-license-form', function (e) {
			e.preventDefault();
		});
		$(document).on('click', '#sca-license-activate', function () {
			var $btn = $(this);
			var key = $('#sca-license-key').val();
			if (!key) return;
			$btn.prop('disabled', true).text('Activating…');
			$.post(SCA.ajaxUrl, {
				action: 'sca_license_save',
				nonce:  SCA.nonce,
				license_key: key
			}).done(function (r) {
				if (r && r.success) {
					window.location.reload();
				} else {
					$btn.prop('disabled', false).text('Activate');
					alert((r && r.data && r.data.message) || 'Activation failed.');
				}
			}).fail(function () {
				$btn.prop('disabled', false).text('Activate');
				alert('Request failed. Check your internet connection.');
			});
		});
		$(document).on('click', '#sca-license-remove', function () {
			if (!confirm('Deactivate this site from your license? You can re-activate anytime.')) return;
			var $btn = $(this);
			$btn.prop('disabled', true).text('Deactivating…');
			$.post(SCA.ajaxUrl, {
				action: 'sca_license_remove',
				nonce:  SCA.nonce
			}).always(function () {
				window.location.reload();
			});
		});
	});
})(jQuery);
