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
			body = '<div class="sca-url-body">'
				+ (sources ? '<div class="sca-sources"><strong>Sources on this page:</strong>' + sources + '</div>' : '')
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
	});
})(jQuery);
