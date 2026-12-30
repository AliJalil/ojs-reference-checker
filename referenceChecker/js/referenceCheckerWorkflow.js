(function () {
  'use strict';

  const cfg = window.ojsReferenceCheckerConfig || null;
  if (!cfg || !cfg.apiBaseUrl) {
    return;
  }

  const ALL_ELEMENT_TYPES = ['tables', 'figures', 'images', 'equations', 'appendices', 'algorithms'];
  const L = cfg.labels || {};
  const defaultTypes = Array.isArray(cfg.defaultCrossRefTypes)
    ? cfg.defaultCrossRefTypes.filter((t) => ALL_ELEMENT_TYPES.includes(t))
    : ALL_ELEMENT_TYPES.slice();

  const state = {
    activeSubmissionId: null,
    files: [],
    selectedFileId: null,
    report: null,
    loading: false,
    running: false,
    syncing: false,
    syncMessage: '',
    error: '',
    filter: 'all',
    search: '',
    expanded: {},
    expandedElements: {},
    activeView: 'references',
    elementFilter: 'all',
    elementSearch: '',
    crossRefTypes: defaultTypes,
    modalOpen: false,
  };

  let lastPolledKey = '';
  let statusFetchTimer = null;
  let asyncPollTimer = null;
  let asyncPollStartedAt = 0;

  function detectSubmissionId() {
    const url = new URL(window.location.href);
    const paramId = url.searchParams.get('workflowSubmissionId');
    if (paramId && /^\d+$/.test(paramId)) {
      return parseInt(paramId, 10);
    }

    const match = url.pathname.match(/\/workflow\/(?:index|access)\/(\d+)/i);
    if (match && match[1]) {
      return parseInt(match[1], 10);
    }

    return null;
  }

  function escapeHtml(str) {
    return String(str == null ? '' : str)
      .replace(/&/g, '&amp;')
      .replace(/</g, '&lt;')
      .replace(/>/g, '&gt;')
      .replace(/"/g, '&quot;')
      .replace(/'/g, '&#39;');
  }

  function reasonLabel(code) {
    if (!code) return '';
    return L['reason_' + code] || code;
  }

  function statusLabel(status) {
    if (status === 'verified') return L.statusVerified || 'Verified';
    if (status === 'partial_match') return L.statusPartial || 'Partial Match';
    if (status === 'suspicious') return L.statusSuspicious || 'Suspicious';
    return L.statusUnverified || 'Not Found';
  }

  function elementTypeLabel(type) {
    const map = {
      tables: L.crossRefTypeTables || 'Tables',
      figures: L.crossRefTypeFigures || 'Figures & Charts',
      images: L.crossRefTypeImages || 'Images, Plates & Maps',
      equations: L.crossRefTypeEquations || 'Equations',
      appendices: L.crossRefTypeAppendices || 'Appendices',
      algorithms: L.crossRefTypeAlgorithms || 'Algorithms & Boxes',
    };
    return map[type] || type;
  }

  function elementIssueLabel(code, detail) {
    const base = L['crossRefIssue_' + code] || code;
    if (detail !== undefined && detail !== null && String(detail) !== '') {
      if (code === 'sequence_gap' || code === 'out_of_sequence_mention' || code === 'duplicate_number') {
        return `${base} ${detail}`;
      }
      if (code === 'uncaptioned_tables' || code === 'uncaptioned_images') {
        return `${base} (${detail})`;
      }
    }
    return base;
  }

  function getCsrfToken() {
    if (cfg.csrfToken) return cfg.csrfToken;
    if (window.pkp && window.pkp.currentUser && window.pkp.currentUser.csrfToken) {
      return window.pkp.currentUser.csrfToken;
    }
    const meta = document.querySelector('meta[name="csrf-token"]');
    return meta ? meta.getAttribute('content') || '' : '';
  }

  function removeWorkflowControls() {
    document.querySelectorAll('.rc-workflow-bar, .rc-floating-trigger').forEach((el) => el.remove());
  }

  function getActiveDialog() {
    const dialogs = Array.from(document.querySelectorAll('[role="dialog"]')).filter(
      (el) => !el.classList.contains('rc-modal') && el.getClientRects().length > 0
    );
    return dialogs.length > 0 ? dialogs[dialogs.length - 1] : null;
  }

  function findWorkflowAnchor() {
    const activeDialog = getActiveDialog();

    if (activeDialog) {
      const dialogSelectors = [
        '.pkpWorkflow__body',
        '[data-cy="workflow-page"]',
        '.pkpSideModal__content',
        '.pkpModalContent',
        'main',
      ];
      for (const sel of dialogSelectors) {
        const el = activeDialog.querySelector(sel);
        if (el) return el;
      }
      const heading = activeDialog.querySelector('h2, h3');
      if (heading && heading.parentElement) {
        return heading.parentElement;
      }
      return null;
    }

    const selectors = [
      '.pkpWorkflow__body',
      '[data-cy="workflow-page"]',
      '.pkpWorkflow__header',
      '.pkp_workflow_content',
      'main',
    ];
    for (const sel of selectors) {
      const el = document.querySelector(sel);
      if (el) return el;
    }
    return null;
  }

  function buildSummaryTagsHtml(report) {
    if (!report || !report.summary) return '';
    const s = report.summary;
    const score = s.integrity_score != null ? s.integrity_score : 0;
    const parts = [];
    parts.push(`<span class="rc-badge rc-badge-verified">${escapeHtml(L.kpiVerified || 'Verified')}: ${s.verified_count || 0}</span>`);
    if ((s.suspicious_count || 0) > 0) {
      parts.push(`<span class="rc-badge rc-badge-suspicious">${escapeHtml(L.kpiSuspicious || 'Suspicious')}: ${s.suspicious_count}</span>`);
    }
    if ((s.uncited_count || 0) > 0) {
      parts.push(`<span class="rc-badge rc-badge-uncited">${escapeHtml(L.kpiUncited || 'Uncited')}: ${s.uncited_count}</span>`);
    }
    if (report.cross_references && report.cross_references.enabled) {
      const crSum = report.cross_references.summary || {};
      if ((crSum.total_issues_count || 0) > 0) {
        parts.push(`<span class="rc-badge rc-badge-uncited">${escapeHtml(L.crossRefKpiIssues || 'Element Issues')}: ${crSum.total_issues_count}</span>`);
      }
    }
    parts.push(`<span class="rc-badge rc-badge-cited">${escapeHtml(L.integrityScore || 'Score')}: ${score}%</span>`);
    return parts.join(' ');
  }

  function renderWorkflowTrigger() {
    removeWorkflowControls();
    if (!state.activeSubmissionId) return;

    const anchor = findWorkflowAnchor();
    const dir = cfg.isRtl ? 'rtl' : 'ltr';

    if (anchor) {
      const bar = document.createElement('div');
      bar.className = 'rc-workflow-bar';
      bar.setAttribute('dir', dir);
      bar.innerHTML = `
        <div class="rc-workflow-bar__info">
          <span class="rc-workflow-bar__title">${escapeHtml(L.button || 'Verify References')}</span>
          ${state.report ? buildSummaryTagsHtml(state.report) : `<span class="rc-workflow-bar__hint">${escapeHtml(L.bannerHint || '')}</span>`}
        </div>
        <div class="rc-toolbar-group">
          <button type="button" class="rc-pkp-btn ${state.report ? '' : 'rc-pkp-btn--primary'}" data-rc-open="1">
            ${escapeHtml(state.report ? (L.button || 'Verify References') : (L.runNow || 'Run Reference Check'))}
          </button>
        </div>
      `;
      anchor.insertBefore(bar, anchor.firstChild);
      const btn = bar.querySelector('[data-rc-open="1"]');
      if (btn) btn.addEventListener('click', openModal);
    } else {
      const fab = document.createElement('button');
      fab.type = 'button';
      fab.className = 'rc-pkp-btn rc-pkp-btn--primary rc-floating-trigger';
      fab.setAttribute('dir', dir);
      fab.textContent = L.button || 'Verify References';
      fab.addEventListener('click', openModal);
      (getActiveDialog() || document.body).appendChild(fab);
    }
  }

  function stopAsyncPolling() {
    if (asyncPollTimer) {
      clearTimeout(asyncPollTimer);
      asyncPollTimer = null;
    }
    asyncPollStartedAt = 0;
  }

  function scheduleAsyncPollingIfNeeded() {
    const status = state.report && state.report.meta ? state.report.meta.status : '';
    if (status === 'queued' || status === 'processing') {
      if (!asyncPollStartedAt) asyncPollStartedAt = Date.now();
      if (asyncPollTimer) clearTimeout(asyncPollTimer);
      asyncPollTimer = setTimeout(() => {
        asyncPollTimer = null;
        if (state.activeSubmissionId && !state.running) {
          fetchStatus(state.activeSubmissionId, state.selectedFileId, true);
        }
      }, 2500);
    } else {
      stopAsyncPolling();
    }
  }

  function forensicAlertLabel(alert) {
    const base = L['forensics_' + alert.code] || alert.code;
    return alert.detail ? `${base} ${alert.detail}` : base;
  }

  function citationStyleLabel(style) {
    return L['style_' + style] || style || '';
  }

  async function fetchStatus(submissionId, fileId, silent) {
    if (!submissionId) return;
    if (!silent) {
      state.loading = true;
      state.error = '';
      if (state.modalOpen) renderModal();
    }

    try {
      const q = fileId ? `?submissionFileId=${encodeURIComponent(fileId)}` : '';
      const res = await fetch(`${cfg.apiBaseUrl}/${submissionId}/reference-checker${q}`, {
        method: 'GET',
        credentials: 'same-origin',
        headers: { Accept: 'application/json' },
      });
      const data = await res.json();
      if (!res.ok) {
        throw new Error(data.error || `HTTP ${res.status}`);
      }
      state.files = Array.isArray(data.files) ? data.files : [];
      state.report = data.report || null;
      if (!silent) {
        state.expanded = {};
        state.expandedElements = {};
      }
      if (state.report && state.report.cross_references && Array.isArray(state.report.cross_references.enabled_types)) {
        state.crossRefTypes = state.report.cross_references.enabled_types.filter((t) => ALL_ELEMENT_TYPES.includes(t));
      }
      if (!state.selectedFileId && state.files.length > 0) {
        state.selectedFileId = state.files[0].id;
      }
      scheduleAsyncPollingIfNeeded();
    } catch (err) {
      state.error = (L.errorPrefix || 'Error: ') + (err && err.message ? err.message : String(err));
      stopAsyncPolling();
    } finally {
      state.loading = false;
      renderWorkflowTrigger();
      if (state.modalOpen) renderModal();
    }
  }

  async function runAudit(forceRefresh, syncFallback) {
    if (!state.activeSubmissionId || state.running) return;
    stopAsyncPolling();
    state.running = true;
    state.error = '';
    renderModal();

    try {
      const headers = {
        Accept: 'application/json',
        'Content-Type': 'application/json',
      };
      const csrf = getCsrfToken();
      if (csrf) {
        headers['X-Csrf-Token'] = csrf;
      }

      const res = await fetch(`${cfg.apiBaseUrl}/${state.activeSubmissionId}/reference-checker/run`, {
        method: 'POST',
        credentials: 'same-origin',
        headers,
        body: JSON.stringify({
          submissionFileId: state.selectedFileId || (state.files[0] ? state.files[0].id : 0),
          forceRefresh: Boolean(forceRefresh),
          syncFallback: Boolean(syncFallback),
          crossRefTypes: state.crossRefTypes.slice(),
        }),
      });
      const data = await res.json();
      if (!res.ok) {
        throw new Error(data.error || `HTTP ${res.status}`);
      }
      state.files = Array.isArray(data.files) ? data.files : state.files;
      state.report = data.report || null;
      state.filter = 'all';
      state.elementFilter = 'all';
      state.expanded = {};
      state.expandedElements = {};
      scheduleAsyncPollingIfNeeded();
    } catch (err) {
      state.error = (L.errorPrefix || 'Error: ') + (err && err.message ? err.message : String(err));
    } finally {
      state.running = false;
      renderWorkflowTrigger();
      if (state.modalOpen) renderModal();
    }
  }

  function openModal() {
    state.modalOpen = true;
    renderModal();
    if (!state.loading && state.files.length === 0 && !state.report) {
      fetchStatus(state.activeSubmissionId, state.selectedFileId);
    }
  }

  function closeModal() {
    state.modalOpen = false;
    const existing = document.getElementById('rcModalBackdrop');
    if (existing) existing.remove();
  }

  function buildExportUrl(format) {
    const fileId = state.selectedFileId || (state.report && state.report.meta ? state.report.meta.submission_file_id : '');
    const params = new URLSearchParams();
    if (fileId) params.set('submissionFileId', String(fileId));
    if (cfg.locale) params.set('locale', cfg.locale);
    if (format) params.set('format', format);
    return `${cfg.apiBaseUrl}/${state.activeSubmissionId}/reference-checker/export?${params.toString()}`;
  }

  function buildAuthorNotesText(report) {
    const refs = Array.isArray(report.references) ? report.references : [];
    const orphans = Array.isArray(report.orphan_citations) ? report.orphan_citations : [];
    const lines = [];
    const isAr = Boolean(cfg.isRtl);

    const flagged = refs.filter((r) => {
      const st = (r.verification && r.verification.verification_status) || 'unverified';
      return st === 'suspicious' || st === 'unverified' || !r.is_cited || r.is_duplicate;
    });
    const missingDois = refs.filter((r) => !r.doi && r.verification && r.verification.discovered_doi);

    const cr = report.cross_references || {};
    const crEnabled = Boolean(cr.enabled);
    const crElements = crEnabled && Array.isArray(cr.elements) ? cr.elements : [];
    const crUncited = crElements.filter((el) => !el.is_cited);
    const crMissing = crEnabled && Array.isArray(cr.missing_targets) ? cr.missing_targets : [];
    const crPositional = crEnabled && Array.isArray(cr.positional_warnings) ? cr.positional_warnings : [];
    const crStructural = crEnabled && Array.isArray(cr.structural_issues) ? cr.structural_issues : [];
    const hasCrIssues = crUncited.length > 0 || crMissing.length > 0 || crPositional.length > 0 || crStructural.length > 0;
    const forensicsAlerts = report.forensics && Array.isArray(report.forensics.alerts) ? report.forensics.alerts : [];

    if (flagged.length === 0 && orphans.length === 0 && missingDois.length === 0 && !hasCrIssues && forensicsAlerts.length === 0) {
      return '';
    }

    if (flagged.length > 0 || orphans.length > 0 || missingDois.length > 0) {
      lines.push(isAr ? 'ملاحظات مراجعة المصادر والمراجع:' : 'Reference & Citation Review Notes:');
      lines.push('');

      flagged.forEach((r) => {
        const idx = r.explicit_number != null ? r.explicit_number : r.index;
        const ver = r.verification || {};
        const notes = [];
        if (ver.verification_status === 'suspicious') {
          notes.push(reasonLabel(ver.reason_code) || (L.statusSuspicious || 'Suspicious'));
        } else if (ver.verification_status === 'unverified') {
          notes.push(reasonLabel(ver.reason_code) || (L.statusUnverified || 'Not found'));
        }
        if (!r.is_cited) {
          notes.push(isAr ? 'غير مستخدم داخل متن البحث' : 'Not cited in text');
        }
        if (r.is_duplicate) {
          notes.push(isAr ? `مكرر للمصدر #${r.duplicate_of}` : `Duplicate of #${r.duplicate_of}`);
        }
        lines.push(`- [#${idx}] ${notes.join(' | ')}`);
        lines.push(`  ${r.raw_text || ''}`);
      });

      if (missingDois.length > 0) {
        lines.push('');
        lines.push(L.authorNotesMissingDoiHeading || (isAr ? 'مراجع موثوقة ينقصها رابط DOI الرسمي (يُرجى إضافته):' : 'Verified references missing their official DOI (please append):'));
        missingDois.forEach((r) => {
          const idx = r.explicit_number != null ? r.explicit_number : r.index;
          const d = r.verification.discovered_doi;
          lines.push(`- [#${idx}] https://doi.org/${d}`);
          lines.push(`  ${r.raw_text || ''}`);
        });
      }

      if (orphans.length > 0) {
        lines.push('');
        lines.push(isAr ? 'اقتباسات مذكورة في المتن بدون مصدر في القائمة:' : 'In-text citations missing from bibliography:');
        orphans.forEach((o) => {
          lines.push(`- ${o.citation || ''}`);
        });
      }
    }

    if (hasCrIssues) {
      if (lines.length > 0) lines.push('');
      lines.push(L.crossRefAuthorNotesHeading || (isAr ? 'ملاحظات الإشارة في المتن إلى الجداول والأشكال والعناصر العلمية:' : 'In-Text Cross-Reference Notes (Tables, Figures & Elements):'));
      lines.push('');
      crUncited.forEach((el) => {
        lines.push(`- [${elementTypeLabel(el.type)} #${el.display_number}] ${L.crossRefIssue_uncited || (isAr ? 'غير مشار إليه في المتن' : 'Not referenced in text')}: ${el.caption || el.label || ''}`);
      });
      crMissing.forEach((mt) => {
        lines.push(`- [${elementTypeLabel(mt.type)}] ${isAr ? 'إشارة في المتن لعنصر غير موجود:' : 'Mention of missing element:'} ${mt.mention || ''}`);
      });
      crPositional.forEach((pw) => {
        lines.push(`- [${elementTypeLabel(pw.type)}] ${isAr ? 'إشارة مكانية غير مرقمة (يُرجى استبدالها برقم محدد):' : 'Vague positional reference (use explicit number):'} ${pw.phrase || ''}`);
      });
      crStructural.forEach((si) => {
        lines.push(`- [${elementTypeLabel(si.type)}] ${elementIssueLabel(si.code, si.detail)}`);
      });
    }

    if (forensicsAlerts.length > 0) {
      if (lines.length > 0) lines.push('');
      lines.push(L.forensicsAuthorNotesHeading || (isAr ? 'ملاحظات النزاهة التحريرية وحداثة المصادر:' : 'Editorial Integrity & Recency Notes:'));
      lines.push('');
      forensicsAlerts.forEach((a) => {
        lines.push(`- ${forensicAlertLabel(a)}`);
      });
    }

    return lines.join('\n');
  }

  function buildEnrichedRefsText(report) {
    if (report.enriched_citations_raw) {
      return String(report.enriched_citations_raw);
    }
    const refs = Array.isArray(report.references) ? report.references : [];
    const isNumbered = Boolean(report.meta && report.meta.is_numbered_style);
    return refs
      .filter((r) => !r.is_duplicate)
      .map((r) => {
        const txt = String(r.enriched_text || r.raw_text || '').trim();
        const idx = r.explicit_number != null ? r.explicit_number : r.index;
        return isNumbered ? `[${idx}] ${txt}` : txt;
      })
      .join('\n');
  }

  async function copyTextToClipboard(text, btn, defaultLabel, doneLabel) {
    try {
      if (navigator.clipboard && navigator.clipboard.writeText) {
        await navigator.clipboard.writeText(text);
      } else {
        const ta = document.createElement('textarea');
        ta.value = text;
        ta.style.position = 'fixed';
        ta.style.opacity = '0';
        document.body.appendChild(ta);
        ta.select();
        document.execCommand('copy');
        ta.remove();
      }
      btn.textContent = doneLabel;
      setTimeout(() => { btn.textContent = defaultLabel; }, 1800);
    } catch (_) {
      window.prompt(defaultLabel, text);
    }
  }

  async function copyAuthorNotes(btn) {
    if (!state.report) return;
    const text = buildAuthorNotesText(state.report);
    const defLabel = L.copyAuthorNotes || 'Copy Author Notes';
    if (!text) {
      btn.textContent = L.noIssuesToCopy || 'No flagged issues';
      setTimeout(() => { btn.textContent = defLabel; }, 1800);
      return;
    }
    await copyTextToClipboard(text, btn, defLabel, L.copiedAuthorNotes || 'Copied');
  }

  async function copyEnrichedReferences(btn) {
    if (!state.report) return;
    const text = buildEnrichedRefsText(state.report);
    if (!text) return;
    await copyTextToClipboard(text, btn, L.copyEnrichedRefs || 'Copy Refs with DOI', L.copiedEnrichedRefs || 'References Copied');
  }

  async function syncToOjsCitations() {
    if (!state.activeSubmissionId || !state.report || state.syncing) return;
    if (!window.confirm(L.syncCitationsConfirm || 'Update OJS Publication Citations with the extracted references and discovered DOIs?')) {
      return;
    }

    state.syncing = true;
    state.error = '';
    state.syncMessage = '';
    renderModal();

    try {
      const headers = {
        Accept: 'application/json',
        'Content-Type': 'application/json',
      };
      const csrf = getCsrfToken();
      if (csrf) {
        headers['X-Csrf-Token'] = csrf;
      }

      const res = await fetch(`${cfg.apiBaseUrl}/${state.activeSubmissionId}/reference-checker/sync-citations`, {
        method: 'POST',
        credentials: 'same-origin',
        headers,
        body: JSON.stringify({
          submissionFileId: state.selectedFileId || (state.report.meta ? state.report.meta.submission_file_id : 0),
        }),
      });
      const data = await res.json();
      if (!res.ok) {
        throw new Error(data.error || `HTTP ${res.status}`);
      }
      state.syncMessage = `${L.syncCitationsSuccess || 'Citations updated'} (${data.syncedCount || 0} / +${data.enrichedDoiCount || 0} DOI)`;
    } catch (err) {
      state.error = (L.errorPrefix || 'Error: ') + (err && err.message ? err.message : String(err));
    } finally {
      state.syncing = false;
      if (state.modalOpen) renderModal();
    }
  }

  function filterReferences(refs) {
    const q = state.search.trim().toLowerCase();
    return refs.filter((r) => {
      const status = (r.verification && r.verification.verification_status) || 'unverified';
      if (state.filter === 'suspicious' && status !== 'suspicious') return false;
      if (state.filter === 'partial_match' && status !== 'partial_match') return false;
      if (state.filter === 'verified' && status !== 'verified') return false;
      if (state.filter === 'unverified' && status !== 'unverified') return false;
      if (state.filter === 'uncited' && r.is_cited) return false;
      if (state.filter === 'missing_doi' && (r.doi || !(r.verification && r.verification.discovered_doi))) return false;
      if (q) {
        const hay = [
          r.raw_text || '',
          r.doi || '',
          r.title || '',
          Array.isArray(r.authors) ? r.authors.join(' ') : '',
          (r.verification && r.verification.matched_record && r.verification.matched_record.title) || '',
        ].join(' ').toLowerCase();
        if (!hay.includes(q)) return false;
      }
      return true;
    });
  }

  function renderTableRow(r) {
    const ver = r.verification || {};
    const status = ver.verification_status || 'unverified';
    const scorePct = Math.round(((ver.confidence_score != null ? ver.confidence_score : 0) * 100));
    const idx = r.explicit_number != null ? r.explicit_number : r.index;
    const rowKey = String(r.index != null ? r.index : idx);
    const isExpanded = Boolean(state.expanded[rowKey]);
    const itemDir = r.language === 'ar' ? 'rtl' : 'ltr';
    const isCited = Boolean(r.is_cited);
    const citCount = r.citation_count || 0;
    const citedInMap = {
      body: L.citedInBody || 'Body',
      footnotes: L.citedInFootnotes || 'Footnotes',
      both: L.citedInBoth || 'Body & Footnotes',
    };
    const citedDetail = isCited && citedInMap[r.cited_in] ? citedInMap[r.cited_in] : '';
    const matched = ver.matched_record || null;
    const isAlert = ver.reason_code === 'doi_metadata_mismatch' || ver.reason_code === 'retracted_work';

    const mainRow = `
      <tr class="rc-row ${status === 'suspicious' ? 'rc-row-suspicious' : ''}">
        <td class="rc-col-idx">${escapeHtml(idx)}</td>
        <td dir="${itemDir}">
          <div class="rc-ref-text">${escapeHtml(r.raw_text || '')}</div>
          <div class="rc-ref-sub">
            ${escapeHtml(reasonLabel(ver.reason_code))}
            ${r.doi ? ` &middot; <a href="https://doi.org/${encodeURIComponent(r.doi)}" target="_blank" rel="noopener noreferrer">${escapeHtml(r.doi)}</a>` : ''}
            ${!r.doi && ver.discovered_doi ? ` &middot; <span class="rc-badge rc-badge-doi-found">${escapeHtml(L.suggestedDoiBadge || 'Suggested DOI')}</span> <a href="https://doi.org/${encodeURIComponent(ver.discovered_doi)}" target="_blank" rel="noopener noreferrer">https://doi.org/${escapeHtml(ver.discovered_doi)}</a>` : ''}
            ${r.is_duplicate ? ` &middot; <span class="rc-badge rc-badge-duplicate">${escapeHtml(L.duplicateBadge || 'Duplicate')} #${escapeHtml(r.duplicate_of)}</span>` : ''}
            ${ver.url_status === 'broken' ? ` &middot; <span class="rc-badge rc-badge-suspicious">${escapeHtml(L.badgeBrokenUrl || 'Broken URL')}</span>` : ''}
            ${matched && matched.is_doaj ? ` &middot; <span class="rc-badge rc-badge-verified">${escapeHtml(L.badgeDoaj || 'DOAJ')}</span>` : ''}
            ${matched && matched.has_correction ? ` &middot; <span class="rc-badge rc-badge-uncited">${escapeHtml(L.badgeCorrection || 'Correction')}</span>` : ''}
            ${r.enriched_source ? ` &middot; <span class="rc-badge rc-badge-cited">${escapeHtml(L.badgeEnriched || 'Embedded Meta')}: ${escapeHtml(r.enriched_source)}</span>` : ''}
          </div>
        </td>
        <td class="rc-col-status">
          <span class="rc-badge rc-badge-${escapeHtml(status)}">${escapeHtml(statusLabel(status))}</span>
          <div class="rc-ref-sub">${scorePct}%${ver.matched_source ? ` &middot; ${escapeHtml(ver.matched_source)}` : ''}</div>
        </td>
        <td class="rc-col-usage">
          <span class="rc-badge ${isCited ? 'rc-badge-cited' : 'rc-badge-uncited'}">
            ${isCited ? `${escapeHtml(L.citedLabel || 'Cited')} (${citCount})` : escapeHtml(L.uncitedLabel || 'Not cited')}
          </span>
          ${citedDetail ? `<div class="rc-ref-sub">${escapeHtml(citedDetail)}</div>` : ''}
        </td>
        <td class="rc-col-actions">
          <button type="button" class="rc-pkp-btn--link" data-rc-toggle="${escapeHtml(rowKey)}" aria-expanded="${isExpanded ? 'true' : 'false'}">
            ${escapeHtml(isExpanded ? (L.detailsHide || 'Hide') : (L.detailsShow || 'Details'))}
          </button>
        </td>
      </tr>
    `;

    if (!isExpanded) {
      return mainRow;
    }

    let matchBlock = '';
    if (matched && matched.title) {
      const mAuthors = Array.isArray(matched.authors) ? matched.authors.slice(0, 4).join(', ') : '';
      matchBlock = `
        <div class="rc-detail-block ${isAlert ? 'is-alert' : ''}">
          <div class="rc-detail-block__title">${escapeHtml(L.matchedRecord || 'Matched Record')} (${escapeHtml(ver.matched_source || '')})</div>
          <div>${matched.url ? `<a href="${escapeHtml(matched.url)}" target="_blank" rel="noopener noreferrer">${escapeHtml(matched.title)}</a>` : escapeHtml(matched.title)}${matched.year ? ` (${escapeHtml(matched.year)})` : ''}</div>
          ${mAuthors || matched.venue ? `<div class="rc-ref-sub">${escapeHtml(mAuthors)}${matched.venue ? ` &middot; ${escapeHtml(matched.venue)}` : ''}</div>` : ''}
        </div>
      `;
    }

    let snippetsBlock = '';
    if (isCited && Array.isArray(r.citation_snippets) && r.citation_snippets.length > 0) {
      const items = r.citation_snippets.map((s) => `<li>${escapeHtml(typeof s === 'string' ? s : s.text)}</li>`).join('');
      snippetsBlock = `
        <div class="rc-detail-block">
          <div class="rc-detail-block__title">${escapeHtml(L.snippetsTitle || 'In-text citation excerpts:')}</div>
          <ul>${items}</ul>
        </div>
      `;
    }

    const links = [];
    if (r.doi) {
      links.push(`<a href="https://doi.org/${encodeURIComponent(r.doi)}" target="_blank" rel="noopener noreferrer">${escapeHtml(L.openDoi || 'DOI')}: ${escapeHtml(r.doi)}</a>`);
    } else if (ver.discovered_doi) {
      links.push(`<a href="https://doi.org/${encodeURIComponent(ver.discovered_doi)}" target="_blank" rel="noopener noreferrer">${escapeHtml(L.suggestedDoiBadge || 'Suggested DOI')}: ${escapeHtml(ver.discovered_doi)}</a>`);
    }
    if (ver.google_scholar_url) {
      links.push(`<a href="${escapeHtml(ver.google_scholar_url)}" target="_blank" rel="noopener noreferrer">${escapeHtml(L.scholarLink || 'Google Scholar')}</a>`);
    }
    if (ver.crossref_search_url) {
      links.push(`<a href="${escapeHtml(ver.crossref_search_url)}" target="_blank" rel="noopener noreferrer">${escapeHtml(L.crossrefLink || 'Crossref')}</a>`);
    }

    return mainRow + `
      <tr class="rc-detail-row">
        <td></td>
        <td colspan="4">
          <div class="rc-detail-grid">${matchBlock}${snippetsBlock}</div>
          <div class="rc-detail-links">${links.join('')}</div>
        </td>
      </tr>
    `;
  }

  function filterElements(elements) {
    const q = state.elementSearch.trim().toLowerCase();
    return elements.filter((el) => {
      if (state.elementFilter === 'issues' && el.is_cited && (!Array.isArray(el.issues) || el.issues.length === 0)) {
        return false;
      } else if (state.elementFilter !== 'all' && state.elementFilter !== 'issues' && el.type !== state.elementFilter) {
        return false;
      }
      if (q) {
        const hay = [
          el.label || '',
          el.display_number || '',
          el.caption || '',
          elementTypeLabel(el.type),
        ].join(' ').toLowerCase();
        if (!hay.includes(q)) return false;
      }
      return true;
    });
  }

  function renderElementRow(el) {
    const rowKey = String(el.id);
    const isExpanded = Boolean(state.expandedElements[rowKey]);
    const isCited = Boolean(el.is_cited);
    const hasIssues = Array.isArray(el.issues) && el.issues.length > 0;
    const locLabel = el.location === 'post_references'
      ? (L.crossRefLocPostRefs || 'After Refs')
      : (L.crossRefLocBody || 'Body');
    const issueBadges = hasIssues
      ? el.issues
        .filter((code) => code !== 'uncited')
        .map((code) => `<span class="rc-badge rc-badge-el-issue">${escapeHtml(elementIssueLabel(code, el.display_number))}</span>`)
        .join(' ')
      : '';

    const mainRow = `
      <tr class="rc-row ${!isCited || issueBadges ? 'rc-row-suspicious' : ''}">
        <td class="rc-col-el-type"><span class="rc-badge rc-badge-el-type">${escapeHtml(elementTypeLabel(el.type))}</span></td>
        <td class="rc-col-el-num">${escapeHtml(el.display_number || el.canonical_id || '')}</td>
        <td>
          <div class="rc-ref-text">${escapeHtml(el.caption || el.label || '')}</div>
          ${issueBadges ? `<div class="rc-ref-sub">${issueBadges}</div>` : ''}
        </td>
        <td class="rc-col-el-loc">${escapeHtml(locLabel)}</td>
        <td class="rc-col-usage">
          <span class="rc-badge ${isCited ? 'rc-badge-cited' : 'rc-badge-uncited'}">
            ${isCited ? `${escapeHtml(L.citedLabel || 'Cited')} (${el.mention_count || 0})` : escapeHtml(L.uncitedLabel || 'Not cited')}
          </span>
        </td>
        <td class="rc-col-actions">
          ${isCited && Array.isArray(el.mentions) && el.mentions.length > 0
            ? `<button type="button" class="rc-pkp-btn--link" data-rc-el-toggle="${escapeHtml(rowKey)}">${escapeHtml(isExpanded ? (L.detailsHide || 'Hide') : (L.detailsShow || 'Details'))}</button>`
            : ''}
        </td>
      </tr>
    `;

    if (!isExpanded || !Array.isArray(el.mentions) || el.mentions.length === 0) {
      return mainRow;
    }

    const items = el.mentions.map((m) => `<li>${escapeHtml(typeof m === 'string' ? m : m.text)}</li>`).join('');
    return mainRow + `
      <tr class="rc-detail-row">
        <td></td>
        <td colspan="5">
          <div class="rc-detail-block">
            <div class="rc-detail-block__title">${escapeHtml(L.crossRefSnippetsTitle || 'In-text mention excerpts:')}</div>
            <ul>${items}</ul>
          </div>
        </td>
      </tr>
    `;
  }

  function renderCrossReferencesPanelHtml(report) {
    const cr = report.cross_references || {};
    const crSum = cr.summary || {};
    const enabledTypes = Array.isArray(cr.enabled_types) ? cr.enabled_types : [];
    const byType = crSum.by_type || {};
    const elements = Array.isArray(cr.elements) ? cr.elements : [];
    const missing = Array.isArray(cr.missing_targets) ? cr.missing_targets : [];
    const positional = Array.isArray(cr.positional_warnings) ? cr.positional_warnings : [];
    const structural = Array.isArray(cr.structural_issues) ? cr.structural_issues : [];

    const summaryCells = enabledTypes.map((t) => {
      const info = byType[t] || { total: 0, uncited: 0, missing: 0, positional: 0, numbering_issues: 0 };
      const issueCnt = (info.uncited || 0) + (info.missing || 0) + (info.positional || 0) + (info.numbering_issues || 0);
      return `
        <div class="rc-pkp-summary__item">
          <div class="rc-pkp-summary__label"><span class="rc-dot ${issueCnt > 0 ? 'rc-dot-partial' : 'rc-dot-verified'}"></span>${escapeHtml(elementTypeLabel(t))}</div>
          <div class="rc-pkp-summary__value">${info.total || 0}${issueCnt > 0 ? ` <span class="rc-badge rc-badge-uncited" style="font-size:10.5px;vertical-align:middle">${issueCnt}</span>` : ''}</div>
        </div>
      `;
    }).join('');

    const missingHtml = missing.length > 0
      ? `<div class="rc-alert-box rc-alert-warn"><h4>${escapeHtml(L.crossRefMissingHeading || 'In-text mentions of missing elements')} (${missing.length})</h4><ul>${missing.map((m) => `<li><strong>${escapeHtml(elementTypeLabel(m.type))} &middot; ${escapeHtml(m.mention)}</strong> &mdash; ${escapeHtml(m.snippet || '')}</li>`).join('')}</ul></div>`
      : '';

    const positionalHtml = positional.length > 0
      ? `<div class="rc-alert-box rc-alert-warn"><h4>${escapeHtml(L.crossRefPositionalHeading || 'Vague positional references')} (${positional.length})</h4><ul>${positional.map((pw) => `<li><strong>${escapeHtml(elementTypeLabel(pw.type))} &middot; ${escapeHtml(pw.phrase)}</strong> &mdash; ${escapeHtml(pw.snippet || '')}</li>`).join('')}</ul></div>`
      : '';

    const structuralHtml = structural.length > 0
      ? `<div class="rc-alert-box"><h4>${escapeHtml(L.crossRefStructuralHeading || 'Numbering & structural issues')} (${structural.length})</h4><ul>${structural.map((si) => `<li><strong>${escapeHtml(elementTypeLabel(si.type))}</strong>: ${escapeHtml(elementIssueLabel(si.code, si.detail))}</li>`).join('')}</ul></div>`
      : '';

    const elTab = (key, label, count) =>
      `<button type="button" class="rc-pkp-tab ${state.elementFilter === key ? 'is-active' : ''}" data-rc-el-filter="${escapeHtml(key)}">${escapeHtml(label)} <span class="rc-pkp-tab__count">${count}</span></button>`;

    const issueElementsCount = elements.filter((e) => !e.is_cited || (Array.isArray(e.issues) && e.issues.length > 0)).length;
    const typeTabs = enabledTypes
      .filter((t) => ((byType[t] && byType[t].total) || 0) > 0)
      .map((t) => elTab(t, elementTypeLabel(t), byType[t].total))
      .join('');

    const filteredEls = filterElements(elements);
    const tableHtml = elements.length === 0
      ? `<div class="rc-state-box" style="border:none">${escapeHtml(L.crossRefNoElements || 'No captions detected.')}</div>`
      : (filteredEls.length > 0
        ? `
          <div class="rc-table-wrap">
            <table class="rc-pkp-table">
              <thead>
                <tr>
                  <th class="rc-col-el-type">${escapeHtml(L.crossRefColType || 'Type')}</th>
                  <th class="rc-col-el-num">${escapeHtml(L.crossRefColNumber || 'No.')}</th>
                  <th>${escapeHtml(L.crossRefColCaption || 'Caption')}</th>
                  <th class="rc-col-el-loc">${escapeHtml(L.crossRefColLocation || 'Location')}</th>
                  <th class="rc-col-usage">${escapeHtml(L.crossRefColUsage || 'In-Text Reference')}</th>
                  <th class="rc-col-actions">${escapeHtml(L.colActions || 'Actions')}</th>
                </tr>
              </thead>
              <tbody>${filteredEls.map(renderElementRow).join('')}</tbody>
            </table>
          </div>
        `
        : `<div class="rc-state-box" style="border:none">${escapeHtml(L.emptyFilter || 'No matching results.')}</div>`);

    return `
      <div class="rc-pkp-summary">
        <div class="rc-pkp-summary__item">
          <div class="rc-pkp-summary__label"><span class="rc-dot rc-dot-total"></span>${escapeHtml(L.crossRefComplianceScore || 'Compliance')}</div>
          <div class="rc-pkp-summary__value">${crSum.compliance_score != null ? crSum.compliance_score : 100}%</div>
        </div>
        ${summaryCells}
      </div>
      ${missingHtml}
      ${positionalHtml}
      ${structuralHtml}
      <div class="rc-panel">
        <div class="rc-pkp-tabs-bar">
          <div class="rc-pkp-tabs" role="tablist">
            ${elTab('all', L.crossRefAllElements || 'All Elements', elements.length)}
            ${elTab('issues', L.crossRefIssuesOnly || 'Issues Only', issueElementsCount)}
            ${typeTabs}
          </div>
          <div class="rc-tabs-search">
            <input type="search" class="rc-search" id="rcElSearchInput" placeholder="${escapeHtml(L.searchPlaceholder || 'Filter...')}" value="${escapeHtml(state.elementSearch)}">
          </div>
        </div>
        ${tableHtml}
      </div>
    `;
  }

  function renderForensicsPanelHtml(report) {
    const f = report.forensics || {};
    const rec = f.recency || {};
    const sc = f.self_citation || {};
    const st = f.style_consistency || {};
    const lv = f.links_and_venues || {};
    const alerts = Array.isArray(f.alerts) ? f.alerts : [];
    const isAr = Boolean(cfg.isRtl);

    const alertsHtml = alerts.length > 0
      ? `<div class="rc-alert-box rc-alert-warn"><h4>${escapeHtml(L.forensicsAlertsHeading || 'Editorial Integrity Alerts')} (${alerts.length})</h4><ul>${alerts.map((a) => `<li><strong>${escapeHtml(forensicAlertLabel(a))}</strong></li>`).join('')}</ul></div>`
      : '';

    const yearRange = rec.oldest_year && rec.newest_year ? `${rec.oldest_year}–${rec.newest_year}` : '—';
    const urlText = `${lv.alive_urls_count || 0} / ${lv.broken_urls_count || 0}`;

    return `
      <div class="rc-pkp-summary">
        <div class="rc-pkp-summary__item">
          <div class="rc-pkp-summary__label"><span class="rc-dot rc-dot-doi"></span>${escapeHtml(L.forensicsRecency5y || 'Last 5 Years')}</div>
          <div class="rc-pkp-summary__value">${rec.recent_5y_pct != null ? rec.recent_5y_pct : 0}%</div>
        </div>
        <div class="rc-pkp-summary__item">
          <div class="rc-pkp-summary__label"><span class="rc-dot rc-dot-verified"></span>${escapeHtml(L.forensicsRecency10y || 'Last 10 Years')}</div>
          <div class="rc-pkp-summary__value">${rec.recent_10y_pct != null ? rec.recent_10y_pct : 0}%</div>
        </div>
        <div class="rc-pkp-summary__item">
          <div class="rc-pkp-summary__label"><span class="rc-dot rc-dot-total"></span>${escapeHtml(L.forensicsMedianYear || 'Median Year')}</div>
          <div class="rc-pkp-summary__value">${escapeHtml(rec.median_year || '—')}</div>
        </div>
        <div class="rc-pkp-summary__item">
          <div class="rc-pkp-summary__label"><span class="rc-dot ${(sc.self_citation_pct || 0) > 25 ? 'rc-dot-suspicious' : 'rc-dot-verified'}"></span>${escapeHtml(L.forensicsSelfCitation || 'Self-Citation')}</div>
          <div class="rc-pkp-summary__value">${sc.submission_authors_provided ? `${sc.self_citation_pct || 0}%` : '—'}</div>
        </div>
        <div class="rc-pkp-summary__item">
          <div class="rc-pkp-summary__label"><span class="rc-dot ${st.is_mixed_style ? 'rc-dot-partial' : 'rc-dot-verified'}"></span>${escapeHtml(L.forensicsStyle || 'Style')}</div>
          <div class="rc-pkp-summary__value" style="font-size:15px">${escapeHtml(citationStyleLabel(st.dominant_style))}</div>
        </div>
        <div class="rc-pkp-summary__item">
          <div class="rc-pkp-summary__label"><span class="rc-dot ${(lv.broken_urls_count || 0) > 0 ? 'rc-dot-suspicious' : 'rc-dot-verified'}"></span>${escapeHtml(L.forensicsUrls || 'URLs (OK/Broken)')}</div>
          <div class="rc-pkp-summary__value">${escapeHtml(urlText)}</div>
        </div>
        <div class="rc-pkp-summary__item">
          <div class="rc-pkp-summary__label"><span class="rc-dot rc-dot-verified"></span>${escapeHtml(L.forensicsDoaj || 'DOAJ')}</div>
          <div class="rc-pkp-summary__value">${lv.doaj_indexed_count || 0}</div>
        </div>
      </div>
      ${alertsHtml}
      <div class="rc-detail-grid">
        <div class="rc-detail-block">
          <div class="rc-detail-block__title">${escapeHtml(L.forensicsRecencyCardTitle || 'Reference Recency & Completeness')}</div>
          <ul>
            <li>${escapeHtml(isAr ? 'المدى الزمني للمراجع:' : 'Publication year span:')} <strong>${escapeHtml(yearRange)}</strong></li>
            <li>${escapeHtml(isAr ? 'مراجع آخر 5 سنوات:' : 'Within last 5 years:')} <strong>${rec.recent_5y_count || 0}</strong> (${rec.recent_5y_pct || 0}%)</li>
            <li>${escapeHtml(isAr ? 'مراجع آخر 10 سنوات:' : 'Within last 10 years:')} <strong>${rec.recent_10y_count || 0}</strong> (${rec.recent_10y_pct || 0}%)</li>
            <li>${escapeHtml(isAr ? 'أقدم من 10 سنوات:' : 'Older than 10 years:')} <strong>${rec.older_count || 0}</strong></li>
            <li>${escapeHtml(isAr ? 'مراجع بدون سنة نشر:' : 'Missing year:')} <strong>${rec.missing_year_count || 0}</strong></li>
            <li>${escapeHtml(isAr ? 'مراجع بدون DOI:' : 'Without DOI:')} <strong>${rec.without_doi_count || 0}</strong></li>
          </ul>
        </div>
        <div class="rc-detail-block">
          <div class="rc-detail-block__title">${escapeHtml(L.forensicsConcentrationCardTitle || 'Author/Venue Concentration')}</div>
          <ul>
            <li>${escapeHtml(isAr ? 'الاستشهاد الذاتي لمؤلفي البحث:' : 'Submission author self-citations:')} <strong>${sc.submission_authors_provided ? `${sc.self_citation_count || 0} (${sc.self_citation_pct || 0}%)` : (isAr ? 'غير محدد' : 'N/A')}</strong></li>
            <li>${escapeHtml(isAr ? 'أكثر مؤلف تكراراً:' : 'Most frequent cited author:')} <strong>${escapeHtml(sc.top_author_name || '—')}</strong> (${sc.top_author_count || 0} / ${sc.top_author_pct || 0}%)</li>
            <li>${escapeHtml(isAr ? 'أكثر مجلة/جهة نشر تكراراً:' : 'Most frequent cited venue:')} <strong>${escapeHtml(sc.top_venue_name || '—')}</strong> (${sc.top_venue_count || 0} / ${sc.top_venue_pct || 0}%)</li>
            <li>${escapeHtml(isAr ? 'مراجع مفهرسة في DOAJ:' : 'DOAJ-indexed articles:')} <strong>${lv.doaj_indexed_count || 0}</strong></li>
            <li>${escapeHtml(isAr ? 'تنويهات تصحيح (Correction/Erratum):' : 'Correction/Erratum notices:')} <strong>${lv.correction_notices_count || 0}</strong></li>
            <li>${escapeHtml(isAr ? 'أبحاث مسحوبة (Retracted):' : 'Retracted works:')} <strong>${lv.retracted_count || 0}</strong></li>
          </ul>
        </div>
      </div>
    `;
  }

  function renderReportBodyHtml(report) {
    const s = report.summary || {};
    const refs = Array.isArray(report.references) ? report.references : [];
    const orphans = Array.isArray(report.orphan_citations) ? report.orphan_citations : [];
    const warnings = Array.isArray(report.warnings) ? report.warnings : [];
    const cr = report.cross_references || {};
    const crEnabled = Boolean(cr.enabled);
    const crSum = cr.summary || {};
    const crTotal = crSum.total_elements || 0;
    const crIssues = crSum.total_issues_count || 0;
    const hasForensics = Boolean(report.forensics && report.forensics.recency);
    const forensicsAlertsCnt = report.forensics && Array.isArray(report.forensics.alerts) ? report.forensics.alerts.length : 0;

    if (!crEnabled && state.activeView === 'elements') {
      state.activeView = 'references';
    }
    if (!hasForensics && state.activeView === 'forensics') {
      state.activeView = 'references';
    }

    const recLevel = s.recommendation_level || 'review_needed';
    const recText = recLevel === 'ready' ? (L.recReady || '') : (recLevel === 'high_risk' ? (L.recHighRisk || '') : (L.recReview || ''));

    const viewSwitcherHtml = `
      <div class="rc-view-switcher">
        <button type="button" class="rc-view-btn ${state.activeView === 'references' ? 'is-active' : ''}" data-rc-view="references">
          <span>${escapeHtml(L.viewReferences || 'References & Citations')}</span>
          <span class="rc-view-btn__count">${s.total_references || 0}</span>
        </button>
        ${crEnabled ? `<button type="button" class="rc-view-btn ${state.activeView === 'elements' ? 'is-active' : ''}" data-rc-view="elements">
          <span>${escapeHtml(L.viewElements || 'In-Text Elements')}</span>
          <span class="rc-view-btn__count">${crTotal}</span>
          ${crIssues > 0 ? `<span class="rc-view-btn__warn">${crIssues}</span>` : ''}
        </button>` : ''}
        ${hasForensics ? `<button type="button" class="rc-view-btn ${state.activeView === 'forensics' ? 'is-active' : ''}" data-rc-view="forensics">
          <span>${escapeHtml(L.viewForensics || 'Integrity & Forensics')}</span>
          ${forensicsAlertsCnt > 0 ? `<span class="rc-view-btn__warn">${forensicsAlertsCnt}</span>` : ''}
        </button>` : ''}
      </div>
    `;

    const score = Math.max(0, Math.min(100, s.integrity_score || 0));

    if (crEnabled && state.activeView === 'elements') {
      return `
        <div class="rc-pkp-notice rc-pkp-notice--${escapeHtml(recLevel)}">
          <span><strong>${escapeHtml(recText)}</strong></span>
          <span class="rc-score-inline">
            <span>${escapeHtml(L.integrityScore || 'Score')}: ${score}%</span>
            <span class="rc-score-track"><span style="width:${score}%"></span></span>
          </span>
        </div>
        ${viewSwitcherHtml}
        ${renderCrossReferencesPanelHtml(report)}
      `;
    }

    if (hasForensics && state.activeView === 'forensics') {
      return `
        <div class="rc-pkp-notice rc-pkp-notice--${escapeHtml(recLevel)}">
          <span><strong>${escapeHtml(recText)}</strong></span>
          <span class="rc-score-inline">
            <span>${escapeHtml(L.integrityScore || 'Score')}: ${score}%</span>
            <span class="rc-score-track"><span style="width:${score}%"></span></span>
          </span>
        </div>
        ${viewSwitcherHtml}
        ${renderForensicsPanelHtml(report)}
      `;
    }

    const warningsHtml = warnings.length > 0
      ? `<div class="rc-alert-box"><h4>${escapeHtml(L.warningsHeading || 'Extraction notes')}</h4><ul>${warnings.map((w) => `<li>${escapeHtml(w)}</li>`).join('')}</ul></div>`
      : '';

    const crNoticeHtml = (crEnabled && crIssues > 0)
      ? `<div class="rc-alert-box rc-alert-warn" style="display:flex;align-items:center;justify-content:space-between;gap:10px;flex-wrap:wrap">
           <span><strong>${escapeHtml(L.crossRefNoticePrefix || 'In-text element issues detected:')}</strong> ${crIssues}</span>
           <button type="button" class="rc-pkp-btn" data-rc-view="elements">${escapeHtml(L.crossRefViewReport || 'View Element Report')}</button>
         </div>`
      : '';

    const orphansHtml = (orphans.length > 0 && (state.filter === 'all' || state.filter === 'orphans'))
      ? `<div class="rc-alert-box rc-alert-warn"><h4>${escapeHtml(L.orphansHeading || 'Orphan citations')} (${orphans.length})</h4><ul>${orphans.map((o) => `<li><strong>${escapeHtml(o.citation)}</strong> &mdash; ${escapeHtml(o.snippet || '')}</li>`).join('')}</ul></div>`
      : '';

    const filteredRefs = state.filter === 'orphans' ? [] : filterReferences(refs);
    const tableHtml = state.filter === 'orphans'
      ? ''
      : (filteredRefs.length > 0
        ? `
          <div class="rc-table-wrap">
            <table class="rc-pkp-table">
              <thead>
                <tr>
                  <th class="rc-col-idx">${escapeHtml(L.colIndex || '#')}</th>
                  <th>${escapeHtml(L.colReference || 'Reference')}</th>
                  <th class="rc-col-status">${escapeHtml(L.colVerification || 'Verification')}</th>
                  <th class="rc-col-usage">${escapeHtml(L.colUsage || 'In-Text Usage')}</th>
                  <th class="rc-col-actions">${escapeHtml(L.colActions || 'Actions')}</th>
                </tr>
              </thead>
              <tbody>${filteredRefs.map(renderTableRow).join('')}</tbody>
            </table>
          </div>
        `
        : `<div class="rc-state-box" style="border:none">${escapeHtml(L.emptyFilter || 'No matching results.')}</div>`);

    const tab = (key, label, count) =>
      `<button type="button" class="rc-pkp-tab ${state.filter === key ? 'is-active' : ''}" data-rc-filter="${escapeHtml(key)}">${escapeHtml(label)} <span class="rc-pkp-tab__count">${count}</span></button>`;

    return `
      <div class="rc-pkp-notice rc-pkp-notice--${escapeHtml(recLevel)}">
        <span><strong>${escapeHtml(recText)}</strong></span>
        <span class="rc-score-inline">
          <span>${escapeHtml(L.integrityScore || 'Score')}: ${score}%</span>
          <span class="rc-score-track"><span style="width:${score}%"></span></span>
        </span>
      </div>

      ${viewSwitcherHtml}

      <div class="rc-pkp-summary">
        <div class="rc-pkp-summary__item">
          <div class="rc-pkp-summary__label"><span class="rc-dot rc-dot-total"></span>${escapeHtml(L.kpiTotal || 'Total')}</div>
          <div class="rc-pkp-summary__value">${s.total_references || 0}</div>
        </div>
        <div class="rc-pkp-summary__item">
          <div class="rc-pkp-summary__label"><span class="rc-dot rc-dot-verified"></span>${escapeHtml(L.kpiVerified || 'Verified')}</div>
          <div class="rc-pkp-summary__value">${s.verified_count || 0}</div>
        </div>
        <div class="rc-pkp-summary__item">
          <div class="rc-pkp-summary__label"><span class="rc-dot rc-dot-partial"></span>${escapeHtml(L.kpiPartial || 'Partial')}</div>
          <div class="rc-pkp-summary__value">${s.partial_count || 0}</div>
        </div>
        <div class="rc-pkp-summary__item">
          <div class="rc-pkp-summary__label"><span class="rc-dot rc-dot-suspicious"></span>${escapeHtml(L.kpiSuspicious || 'Suspicious')}</div>
          <div class="rc-pkp-summary__value">${s.suspicious_count || 0}</div>
        </div>
        <div class="rc-pkp-summary__item">
          <div class="rc-pkp-summary__label"><span class="rc-dot rc-dot-unverified"></span>${escapeHtml(L.kpiUnverified || 'Not Found')}</div>
          <div class="rc-pkp-summary__value">${s.unverified_count || 0}</div>
        </div>
        <div class="rc-pkp-summary__item">
          <div class="rc-pkp-summary__label"><span class="rc-dot rc-dot-uncited"></span>${escapeHtml(L.kpiUncited || 'Uncited')}</div>
          <div class="rc-pkp-summary__value">${s.uncited_count || 0}</div>
        </div>
        ${(s.missing_doi_found_count || 0) > 0 ? `<div class="rc-pkp-summary__item">
          <div class="rc-pkp-summary__label"><span class="rc-dot rc-dot-doi"></span>${escapeHtml(L.kpiMissingDoiFound || 'DOI Found')}</div>
          <div class="rc-pkp-summary__value">${s.missing_doi_found_count}</div>
        </div>` : ''}
        ${crEnabled ? `<div class="rc-pkp-summary__item">
          <div class="rc-pkp-summary__label"><span class="rc-dot ${crIssues > 0 ? 'rc-dot-partial' : 'rc-dot-verified'}"></span>${escapeHtml(L.crossRefKpiElements || 'Elements')}</div>
          <div class="rc-pkp-summary__value">${crTotal}</div>
        </div>` : ''}
      </div>

      ${warningsHtml}
      ${crNoticeHtml}
      ${orphansHtml}

      <div class="rc-panel">
        <div class="rc-pkp-tabs-bar">
          <div class="rc-pkp-tabs" role="tablist">
            ${tab('all', L.filterAll || 'All', refs.length)}
            ${tab('suspicious', L.filterSuspicious || 'Suspicious', s.suspicious_count || 0)}
            ${tab('uncited', L.filterUncited || 'Uncited', s.uncited_count || 0)}
            ${(s.missing_doi_found_count || 0) > 0 ? tab('missing_doi', L.filterMissingDoi || 'Suggested DOI', s.missing_doi_found_count) : ''}
            ${tab('partial_match', L.filterPartial || 'Partial', s.partial_count || 0)}
            ${tab('verified', L.filterVerified || 'Verified', s.verified_count || 0)}
            ${tab('unverified', L.filterUnverified || 'Not Found', s.unverified_count || 0)}
            ${orphans.length > 0 ? tab('orphans', L.filterOrphans || 'Orphans', orphans.length) : ''}
          </div>
          <div class="rc-tabs-search">
            <input type="search" class="rc-search" id="rcSearchInput" placeholder="${escapeHtml(L.searchPlaceholder || 'Filter...')}" value="${escapeHtml(state.search)}">
          </div>
        </div>
        ${tableHtml}
      </div>
    `;
  }

  function renderModal() {
    const mountTarget = getActiveDialog() || document.body;
    let backdrop = document.getElementById('rcModalBackdrop');
    if (!backdrop) {
      backdrop = document.createElement('div');
      backdrop.id = 'rcModalBackdrop';
      backdrop.className = 'rc-modal-backdrop';
      backdrop.setAttribute('dir', cfg.isRtl ? 'rtl' : 'ltr');
      backdrop.addEventListener('click', (e) => {
        if (e.target === backdrop) closeModal();
      });
      mountTarget.appendChild(backdrop);
    } else if (backdrop.parentElement !== mountTarget) {
      mountTarget.appendChild(backdrop);
    }

    const fileOptions = state.files
      .map((f) => `<option value="${f.id}" ${Number(state.selectedFileId) === Number(f.id) ? 'selected' : ''}>${escapeHtml(f.name)} (${escapeHtml(String(f.ext || '').toUpperCase())})</option>`)
      .join('');

    let bodyHtml = '';
    if (state.error) {
      bodyHtml += `<div class="rc-error-banner">${escapeHtml(state.error)}</div>`;
    }
    if (state.syncMessage) {
      bodyHtml += `<div class="rc-pkp-notice rc-pkp-notice--ready"><span><strong>${escapeHtml(state.syncMessage)}</strong></span></div>`;
    }

    const reportStatus = state.report && state.report.meta ? state.report.meta.status : '';
    const isQueuedOrProcessing = reportStatus === 'queued' || reportStatus === 'processing';
    if (state.running) {
      bodyHtml += `<div class="rc-state-box"><div class="rc-spinner"></div><div>${escapeHtml(L.running || 'Verifying...')}</div></div>`;
    } else if (state.loading) {
      bodyHtml += `<div class="rc-state-box"><div class="rc-spinner"></div></div>`;
    } else if (isQueuedOrProcessing) {
      const msg = reportStatus === 'processing' ? (L.processingStatus || 'Running in background...') : (L.queuedStatus || 'Queued in background...');
      bodyHtml += `<div class="rc-state-box"><div class="rc-spinner"></div><div style="margin-bottom:10px">${escapeHtml(msg)}</div><button type="button" class="rc-pkp-btn rc-pkp-btn--primary" id="rcRunSyncFallbackBtn">${escapeHtml(L.runDirectlyNow || 'Run Directly Now')}</button></div>`;
    } else if (state.report) {
      bodyHtml += renderReportBodyHtml(state.report);
    } else if (state.files.length === 0) {
      bodyHtml += `<div class="rc-state-box">${escapeHtml(L.noFiles || 'No files found.')}</div>`;
    } else {
      bodyHtml += `<div class="rc-state-box">${escapeHtml(L.noReportYet || 'No report yet.')}</div>`;
    }

    const checkedAt = state.report && state.report.meta && state.report.meta.generated_at ? state.report.meta.generated_at : '';

    backdrop.innerHTML = `
      <div class="rc-modal" role="dialog" aria-modal="true" aria-label="${escapeHtml(L.modalTitle || 'Reference Report')}">
        <div class="rc-modal__header">
          <div class="rc-modal__heading-group">
            <span class="rc-modal__eyebrow">${escapeHtml(L.breadcrumb || 'Editorial Verification')} #${escapeHtml(state.activeSubmissionId || '')}${checkedAt ? ` &middot; ${escapeHtml(L.checkedAt || '')} ${escapeHtml(checkedAt)}` : ''}</span>
            <h2 class="rc-modal__title">${escapeHtml(L.modalTitle || 'Reference Verification Report')}</h2>
          </div>
          <button type="button" class="rc-modal__close" id="rcModalClose" aria-label="${escapeHtml(L.close || 'Close')}">&times;</button>
        </div>
        <div class="rc-modal__toolbar">
          <div class="rc-toolbar-group">
            ${state.files.length > 0 ? `<label for="rcFileSelect"><strong>${escapeHtml(L.selectFile || 'File:')}</strong></label><select id="rcFileSelect" class="rc-select">${fileOptions}</select>` : ''}
            <button type="button" class="rc-pkp-btn rc-pkp-btn--primary" id="rcRunBtn" ${state.running || state.files.length === 0 ? 'disabled' : ''}>
              ${escapeHtml(state.report ? (L.rerun || 'Re-scan') : (L.runNow || 'Run Reference Check'))}
            </button>
          </div>
          <div class="rc-toolbar-group">
            ${state.report ? `<button type="button" class="rc-pkp-btn" id="rcSyncCitationsBtn" ${state.syncing ? 'disabled' : ''}>${escapeHtml(state.syncing ? (L.syncingCitations || 'Syncing...') : (L.syncCitationsBtn || 'Sync to OJS Citations'))}</button>` : ''}
            ${state.report ? `<button type="button" class="rc-pkp-btn" id="rcCopyEnrichedBtn">${escapeHtml(L.copyEnrichedRefs || 'Copy Refs with DOI')}</button>` : ''}
            ${state.report ? `<button type="button" class="rc-pkp-btn" id="rcCopyNotesBtn">${escapeHtml(L.copyAuthorNotes || 'Copy Author Notes')}</button>` : ''}
            ${state.report ? `<a class="rc-pkp-btn" href="${escapeHtml(buildExportUrl('csv'))}">${escapeHtml(L.exportCsv || 'Export CSV')}</a>` : ''}
            ${state.report ? `<a class="rc-pkp-btn" href="${escapeHtml(buildExportUrl('html'))}" target="_blank" rel="noopener noreferrer">${escapeHtml(L.export || 'Print / PDF')}</a>` : ''}
          </div>
        </div>
        <div class="rc-element-selector">
          <span class="rc-element-selector__title">${escapeHtml(L.crossRefSelectorLabel || 'In-Text Cross-Ref Elements:')}</span>
          <div class="rc-element-selector__list">
            ${ALL_ELEMENT_TYPES.map((t) => `<label class="rc-element-check"><input type="checkbox" data-rc-cr-type="${escapeHtml(t)}" ${state.crossRefTypes.includes(t) ? 'checked' : ''} ${state.running ? 'disabled' : ''}> <span>${escapeHtml(elementTypeLabel(t))}</span></label>`).join('')}
          </div>
        </div>
        <div class="rc-modal__body">${bodyHtml}</div>
      </div>
    `;

    const closeBtn = backdrop.querySelector('#rcModalClose');
    if (closeBtn) closeBtn.addEventListener('click', closeModal);

    const fileSelect = backdrop.querySelector('#rcFileSelect');
    if (fileSelect) {
      fileSelect.addEventListener('change', (e) => {
        state.selectedFileId = parseInt(e.target.value, 10) || null;
        fetchStatus(state.activeSubmissionId, state.selectedFileId);
      });
    }

    backdrop.querySelectorAll('[data-rc-cr-type]').forEach((chk) => {
      chk.addEventListener('change', () => {
        const selected = [];
        backdrop.querySelectorAll('[data-rc-cr-type]').forEach((el) => {
          if (el.checked) {
            selected.push(el.getAttribute('data-rc-cr-type'));
          }
        });
        state.crossRefTypes = ALL_ELEMENT_TYPES.filter((t) => selected.includes(t));
      });
    });

    backdrop.querySelectorAll('[data-rc-view]').forEach((btn) => {
      btn.addEventListener('click', () => {
        state.activeView = btn.getAttribute('data-rc-view') || 'references';
        renderModal();
      });
    });

    backdrop.querySelectorAll('[data-rc-el-filter]').forEach((btn) => {
      btn.addEventListener('click', () => {
        state.elementFilter = btn.getAttribute('data-rc-el-filter') || 'all';
        renderModal();
      });
    });

    backdrop.querySelectorAll('[data-rc-el-toggle]').forEach((btn) => {
      btn.addEventListener('click', () => {
        const key = btn.getAttribute('data-rc-el-toggle');
        if (!key) return;
        state.expandedElements[key] = !state.expandedElements[key];
        renderModal();
      });
    });

    const elSearchInput = backdrop.querySelector('#rcElSearchInput');
    if (elSearchInput) {
      elSearchInput.addEventListener('input', (e) => {
        state.elementSearch = e.target.value;
        renderModal();
        const freshInput = document.getElementById('rcElSearchInput');
        if (freshInput) {
          freshInput.focus();
          const len = freshInput.value.length;
          freshInput.setSelectionRange(len, len);
        }
      });
    }

    const runBtn = backdrop.querySelector('#rcRunBtn');
    if (runBtn) runBtn.addEventListener('click', () => runAudit(Boolean(state.report), false));

    const fallbackBtn = backdrop.querySelector('#rcRunSyncFallbackBtn');
    if (fallbackBtn) fallbackBtn.addEventListener('click', () => runAudit(true, true));

    const syncBtn = backdrop.querySelector('#rcSyncCitationsBtn');
    if (syncBtn) syncBtn.addEventListener('click', syncToOjsCitations);

    const copyEnrichedBtn = backdrop.querySelector('#rcCopyEnrichedBtn');
    if (copyEnrichedBtn) copyEnrichedBtn.addEventListener('click', () => copyEnrichedReferences(copyEnrichedBtn));

    const copyBtn = backdrop.querySelector('#rcCopyNotesBtn');
    if (copyBtn) copyBtn.addEventListener('click', () => copyAuthorNotes(copyBtn));

    backdrop.querySelectorAll('[data-rc-filter]').forEach((btn) => {
      btn.addEventListener('click', () => {
        state.filter = btn.getAttribute('data-rc-filter') || 'all';
        renderModal();
      });
    });

    backdrop.querySelectorAll('[data-rc-toggle]').forEach((btn) => {
      btn.addEventListener('click', () => {
        const key = btn.getAttribute('data-rc-toggle');
        if (!key) return;
        state.expanded[key] = !state.expanded[key];
        renderModal();
      });
    });

    const searchInput = backdrop.querySelector('#rcSearchInput');
    if (searchInput) {
      searchInput.addEventListener('input', (e) => {
        state.search = e.target.value;
        renderModal();
        const freshInput = document.getElementById('rcSearchInput');
        if (freshInput) {
          freshInput.focus();
          const len = freshInput.value.length;
          freshInput.setSelectionRange(len, len);
        }
      });
    }
  }

  function syncActiveSubmission() {
    const newId = detectSubmissionId();
    const key = newId ? `${newId}:${window.location.pathname}:${window.location.search}` : '';

    if (newId !== state.activeSubmissionId) {
      state.activeSubmissionId = newId;
      state.files = [];
      state.selectedFileId = null;
      state.report = null;
      state.error = '';
      state.filter = 'all';
      state.search = '';
      state.expanded = {};
      state.expandedElements = {};
      state.activeView = 'references';
      state.elementFilter = 'all';
      state.elementSearch = '';
      if (!newId) {
        closeModal();
        removeWorkflowControls();
        lastPolledKey = '';
        return;
      }

      clearTimeout(statusFetchTimer);
      statusFetchTimer = setTimeout(() => fetchStatus(newId, null), 120);
    }

    if (newId && key !== lastPolledKey) {
      lastPolledKey = key;
      setTimeout(renderWorkflowTrigger, 200);
    } else if (newId && !document.querySelector('.rc-workflow-bar')) {
      renderWorkflowTrigger();
    }
  }

  const origPushState = history.pushState;
  history.pushState = function () {
    const ret = origPushState.apply(this, arguments);
    setTimeout(syncActiveSubmission, 80);
    return ret;
  };
  const origReplaceState = history.replaceState;
  history.replaceState = function () {
    const ret = origReplaceState.apply(this, arguments);
    setTimeout(syncActiveSubmission, 80);
    return ret;
  };
  window.addEventListener('popstate', () => setTimeout(syncActiveSubmission, 80));

  document.addEventListener('keydown', (e) => {
    if (e.key === 'Escape' && state.modalOpen) closeModal();
  });

  let obsTimer = null;
  const observer = new MutationObserver(() => {
    if (obsTimer) return;
    obsTimer = setTimeout(() => {
      obsTimer = null;
      syncActiveSubmission();
    }, 300);
  });

  if (document.body) {
    observer.observe(document.body, { childList: true, subtree: true });
    syncActiveSubmission();
  } else {
    document.addEventListener('DOMContentLoaded', () => {
      observer.observe(document.body, { childList: true, subtree: true });
      syncActiveSubmission();
    });
  }
})();
