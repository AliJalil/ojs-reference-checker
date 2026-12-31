(function () {
  'use strict';

  const cfg = window.ojsReferenceCheckerConfig || null;
  if (!cfg || !cfg.apiBaseUrl) {
    return;
  }

  const ALL_ELEMENT_TYPES = ['tables', 'figures', 'images', 'equations', 'appendices', 'algorithms'];
  const L = cfg.labels || {};
  const isAr = Boolean(cfg.isRtl);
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
    expandedContexts: {},
    approvedFixes: {},
    resolvedFindings: {},
    revisions: [],
    activePolicy: null,
    showActivePolicy: false,
    journalAnalytics: null,
    activeView: 'overview',
    evidenceSeverity: 'all',
    evidenceModule: 'all',
    evidenceSearch: '',
    subTabCitations: 'context',
    subTabStructure: 'structure',
    subTabIntegrity: 'ethics',
    subTabRevisions: 'revisions',
    subTabOverview: 'overview',
    feedbackDraftEdits: {},
    feedbackFilter: 'all',
    feedbackSaving: false,
    elementFilter: 'all',
    elementSearch: '',
    contextFilter: 'all',
    contextSearch: '',
    statFilter: 'all',
    statSearch: '',
    ethicsFilter: 'all',
    ethicsSearch: '',
    imageFilter: 'all',
    imageSearch: '',
    abstractFilter: 'all',
    abstractSearch: '',
    structureFilter: 'all',
    structureSearch: '',
    reuseFilter: 'all',
    reuseSearch: '',
    anomalyFilter: 'all',
    anomalySearch: '',
    policyFilter: 'all',
    policySearch: '',
    revisionTab: 'issues',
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

  function safeHttpUrl(url) {
    const s = String(url == null ? '' : url).trim();
    if (!/^https?:\/\/[^\s<>"]+$/i.test(s)) return '';
    return s;
  }

  function safeImageDataUri(uri) {
    const s = String(uri == null ? '' : uri).trim();
    return /^data:image\/(?:png|jpeg|jpg|gif);base64,[A-Za-z0-9+/=]+$/.test(s) ? s : '';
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
      state.activePolicy = data.active_policy || null;
      state.revisions = Array.isArray(data.revisions) ? data.revisions : [];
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

  async function saveFeedbackDecisionApi(itemKey, status, item) {
    if (!state.activeSubmissionId || state.feedbackSaving) return;
    state.feedbackSaving = true;
    try {
      const editedText = state.feedbackDraftEdits[itemKey] != null ? state.feedbackDraftEdits[itemKey] : (item.edited_comment || '');
      const res = await fetch(`${cfg.apiBaseUrl}/${state.activeSubmissionId}/reference-checker/feedback/decision`, {
        method: 'POST',
        credentials: 'same-origin',
        headers: {
          'Content-Type': 'application/json',
          Accept: 'application/json',
          'X-Csrf-Token': getCsrfToken(),
        },
        body: JSON.stringify({
          submissionFileId: state.selectedFileId,
          report_id: (state.report && state.report.meta) ? state.report.meta.report_id : null,
          item_key: itemKey,
          decision_status: status,
          section_key: item.section_key || 'full_manuscript',
          requirement_level: item.requirement_level || 'recommendation',
          original_comment_en: item.comment_en || '',
          original_comment_ar: item.comment_ar || '',
          edited_comment: status === 'modified' ? editedText : (item.edited_comment || null),
        }),
      });
      const data = await res.json();
      if (!res.ok) throw new Error(data.error || `HTTP ${res.status}`);
      if (data.editorial_feedback && state.report) {
        state.report.editorial_feedback = data.editorial_feedback;
      }
    } catch (e) {
      state.error = (L.errorPrefix || 'Error: ') + (e && e.message ? e.message : String(e));
    } finally {
      state.feedbackSaving = false;
      renderModal();
    }
  }

  function renderFeedbackAssistantPanelHtml(report) {
    const fb = report.editorial_feedback || {};
    const sum = fb.summary || {};
    const pre = fb.pre_review_assessment || {};
    const sections = Array.isArray(fb.sections) ? fb.sections : [];
    const copy = fb.copy_ready || {};

    const readinessText = isAr ? (pre.readiness_summary_ar || pre.readiness_summary_en || '') : (pre.readiness_summary_en || '');
    const approvedText = isAr ? (copy.approved_only_ar || copy.approved_only_en || '') : (copy.approved_only_en || '');
    const fullText = isAr ? (copy.full_draft_ar || copy.full_draft_en || '') : (copy.full_draft_en || '');

    const secCards = sections.map((sec) => {
      const secTitle = isAr ? (sec.title_ar || sec.title_en || '') : (sec.title_en || '');
      const visibleItems = (sec.items || []).filter((it) => {
        if (state.feedbackFilter === 'mandatory' && it.requirement_level !== 'mandatory') return false;
        if (state.feedbackFilter === 'recommendation' && it.requirement_level !== 'recommendation') return false;
        if (state.feedbackFilter === 'approved' && !['approved', 'modified'].includes(it.decision_status)) return false;
        if (state.feedbackFilter === 'rejected' && it.decision_status !== 'rejected') return false;
        return true;
      });
      if (visibleItems.length === 0) return '';

      const itemRows = visibleItems.map((it) => {
        const key = it.item_key || '';
        const dec = it.decision_status || 'pending';
        const isMand = it.requirement_level === 'mandatory';
        const currentDraft = state.feedbackDraftEdits[key] != null
          ? state.feedbackDraftEdits[key]
          : (isAr ? (it.effective_comment_ar || it.comment_ar || '') : (it.effective_comment_en || it.comment_en || ''));
        const decBadgeCls = dec === 'rejected' ? 'rc-badge-unverified' : (['approved', 'modified'].includes(dec) ? 'rc-badge-verified' : 'rc-badge-partial_match');
        return `
          <tr class="rc-row ${dec === 'rejected' ? 'rc-row-resolved' : (isMand ? 'rc-row-suspicious' : '')}">
            <td class="rc-col-status">
              <span class="rc-badge ${isMand ? 'rc-badge-suspicious' : 'rc-badge-partial_match'}">${escapeHtml(it.requirement_level || 'recommendation')}</span>
              <div class="rc-ref-sub"><span class="rc-badge ${decBadgeCls}">${escapeHtml(dec)}</span></div>
            </td>
            <td class="rc-ref-sub"><strong>${escapeHtml(it.location || '')}</strong><br>${escapeHtml(it.module_id || '')}</td>
            <td>
              <textarea class="rc-search" rows="2" style="width:100%;max-width:none;resize:vertical" data-rc-fb-edit="${escapeHtml(key)}">${escapeHtml(currentDraft)}</textarea>
              <div class="rc-toolbar-group" style="margin-top:6px">
                <button type="button" class="rc-pkp-btn" data-rc-fb-decide="approved" data-rc-fb-key="${escapeHtml(key)}">${escapeHtml(L.feedbackApprove || 'Approve')}</button>
                <button type="button" class="rc-pkp-btn" data-rc-fb-decide="modified" data-rc-fb-key="${escapeHtml(key)}">${escapeHtml(L.feedbackSaveEdit || 'Save Edit')}</button>
                <button type="button" class="rc-pkp-btn" data-rc-fb-decide="rejected" data-rc-fb-key="${escapeHtml(key)}">${escapeHtml(L.feedbackReject || 'Reject')}</button>
              </div>
            </td>
          </tr>
        `;
      }).join('');

      return `
        <section class="rc-card" style="margin-bottom:12px">
          <div class="rc-card__head"><span>${escapeHtml(secTitle)}</span><span class="rc-ref-sub">Mandatory: ${sec.mandatory_count || 0} &middot; Rec: ${sec.recommendation_count || 0}</span></div>
          <div class="rc-table-wrap"><table class="rc-pkp-table"><tbody>${itemRows}</tbody></table></div>
        </section>
      `;
    }).join('');

    const fbTab = (k, label, cnt) => `<button type="button" class="rc-pkp-tab ${state.feedbackFilter === k ? 'is-active' : ''}" data-rc-fb-filter="${k}">${escapeHtml(label)} <span class="rc-pkp-tab__count">${cnt}</span></button>`;

    return `
      <div class="rc-alert-box" style="margin-bottom:10px">
        <div><strong>${escapeHtml(readinessText)}</strong></div>
        <div class="rc-ref-sub" style="margin-top:4px">${escapeHtml(L.feedbackNoAutoSendNotice || 'Manual editorial send only — never sent automatically.')}</div>
      </div>
      <div class="rc-sev-strip">
        <span class="rc-sev-pill rc-sev-pill--blocking">Mandatory: ${sum.mandatory_count || 0}</span>
        <span class="rc-sev-pill rc-sev-pill--warning">Recommendations: ${sum.recommendation_count || 0}</span>
        <span class="rc-sev-pill">Approved/Modified: ${(sum.approved_count || 0) + (sum.modified_count || 0)}</span>
        <span class="rc-sev-pill">Rejected: ${sum.rejected_count || 0}</span>
      </div>
      <div class="rc-toolbar-group" style="margin-bottom:10px">
        <button type="button" class="rc-pkp-btn rc-pkp-btn--primary" id="rcFbCopyApprovedBtn" ${!approvedText ? 'disabled' : ''}>${escapeHtml(L.feedbackCopyApproved || 'Copy Approved Notes')}</button>
        <button type="button" class="rc-pkp-btn" id="rcFbCopyFullBtn" ${!fullText ? 'disabled' : ''}>${escapeHtml(L.feedbackCopyFull || 'Copy Full Draft')}</button>
      </div>
      <div class="rc-panel" style="margin-bottom:12px">
        <div class="rc-pkp-tabs-bar">
          <div class="rc-pkp-tabs" role="tablist">
            ${fbTab('all', L.filterAll || 'All', sum.total_items || 0)}
            ${fbTab('mandatory', 'Mandatory', sum.mandatory_count || 0)}
            ${fbTab('recommendation', 'Recommendations', sum.recommendation_count || 0)}
            ${fbTab('approved', 'Approved/Edited', (sum.approved_count || 0) + (sum.modified_count || 0))}
            ${fbTab('rejected', 'Rejected', sum.rejected_count || 0)}
          </div>
        </div>
      </div>
      ${secCards || `<div class="rc-state-box">${escapeHtml(L.emptyFilter || 'No feedback items in this filter.')}</div>`}
    `;
  }

  async function fetchJournalAnalytics(submissionId) {
    if (!submissionId) return;
    try {
      const res = await fetch(`${cfg.apiBaseUrl}/${submissionId}/reference-checker/analytics`, {
        method: 'GET',
        credentials: 'same-origin',
        headers: { Accept: 'application/json' },
      });
      if (!res.ok) return;
      state.journalAnalytics = await res.json();
      if (state.modalOpen && state.activeView === 'analytics') {
        renderModal();
      }
    } catch (e) {
      // Non-fatal analytics fetch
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
    const crFindings = crEnabled && Array.isArray(cr.findings) ? cr.findings : [];
    const hasCrIssues = crUncited.length > 0 || crMissing.length > 0 || crPositional.length > 0 || crStructural.length > 0 || crFindings.length > 0;
    const forensicsAlerts = report.forensics && Array.isArray(report.forensics.alerts) ? report.forensics.alerts : [];
    const cc = report.citation_context || {};
    const ccUnrelated = Array.isArray(cc.unrelated_citations) ? cc.unrelated_citations : [];
    const ccUnsupported = Array.isArray(cc.unsupported_claims) ? cc.unsupported_claims : [];
    const ccConcAlerts = cc.repeated_and_concentrated && Array.isArray(cc.repeated_and_concentrated.alerts) ? cc.repeated_and_concentrated.alerts : [];
    const hasCcIssues = ccUnrelated.length > 0 || ccUnsupported.length > 0 || ccConcAlerts.length > 0;
    const sa = report.statistical_audit || {};
    const saDeficiencies = sa.enabled && Array.isArray(sa.deficiencies) ? sa.deficiencies : [];
    const saRecs = sa.enabled && Array.isArray(sa.recommendations) ? sa.recommendations : [];
    const hasSaIssues = saDeficiencies.length > 0 || saRecs.length > 0;
    const ec = report.ethics_compliance || {};
    const ecFindings = ec.enabled && Array.isArray(ec.findings) ? ec.findings : [];
    const hasEcIssues = ecFindings.length > 0;
    const ii = report.image_integrity || {};
    const iiFindings = ii.enabled && Array.isArray(ii.findings) ? ii.findings : [];
    const hasIiIssues = iiFindings.length > 0;
    const ac = report.abstract_consistency || {};
    const acFindings = ac.enabled && Array.isArray(ac.findings) ? ac.findings : [];
    const hasAcIssues = acFindings.length > 0;

    if (flagged.length === 0 && orphans.length === 0 && missingDois.length === 0 && !hasCrIssues && forensicsAlerts.length === 0 && !hasCcIssues && !hasSaIssues && !hasEcIssues && !hasIiIssues && !hasAcIssues) {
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
      crFindings
        .filter((f) => ['caption_validation', 'duplicate_elements', 'attribution_and_notes', 'table_consistency', 'figure_consistency', 'equation_validation', 'appendix_validation'].includes(f.category || ''))
        .forEach((f) => {
          const msg = isAr ? (f.message_ar || f.message_en || '') : (f.message_en || '');
          const loc = f.location || {};
          const pTxt = typeof loc.paragraph_index === 'number' ? `P${loc.paragraph_index + 1}` : (loc.section || '');
          lines.push(`- [${elementTypeLabel(f.element_type)} | ${f.severity || ''} | ${pTxt}] ${msg}`);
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

    if (ccUnrelated.length > 0) {
      if (lines.length > 0) lines.push('');
      lines.push(L.contextAuthorNotesUnrelatedHeading || (isAr ? 'استشهادات تبدو غير مرتبطة موضوعياً بالسياق العلمي (يُرجى التحقق):' : 'Citations appearing topically unrelated to the surrounding discussion (please verify):'));
      lines.push('');
      ccUnrelated.forEach((u) => {
        lines.push(`- ${u.citation_marker || ''} | ${u.sentence_text || ''}`);
        if (u.evidence_notes) lines.push(`  (${u.evidence_notes})`);
      });
    }

    if (ccUnsupported.length > 0) {
      if (lines.length > 0) lines.push('');
      lines.push(L.contextAuthorNotesUnsupportedHeading || (isAr ? 'ادعاءات علمية مهمة وردت بدون مصادر داعمة:' : 'Important scientific claims lacking supporting citations:'));
      lines.push('');
      ccUnsupported.forEach((uc) => {
        lines.push(`- [${uc.claim_type || ''}] ${uc.sentence_text || ''}`);
      });
    }

    if (ccConcAlerts.length > 0) {
      if (lines.length > 0) lines.push('');
      lines.push(L.contextAuthorNotesConcentrationHeading || (isAr ? 'ملاحظات التكرار المفرط وتركيز الاستشهادات:' : 'Excessive repetition and citation concentration notes:'));
      lines.push('');
      ccConcAlerts.forEach((al) => {
        lines.push(`- ${al.code || ''}: ${al.detail || ''}`);
      });
    }

    if (hasSaIssues) {
      if (lines.length > 0) lines.push('');
      lines.push(L.statAuthorNotesHeading || (isAr ? 'ملاحظات التدقيق الإحصائي والاتساق الرقمي:' : 'Statistical Reporting & Numerical Consistency Notes:'));
      lines.push('');
      saDeficiencies.concat(saRecs).forEach((f) => {
        const msg = isAr ? (f.message_ar || f.message_en || '') : (f.message_en || f.message_ar || '');
        const sev = f.severity === 'deficiency' ? (L.statSeverityDeficiency || 'Deficiency') : (L.statSeverityRecommendation || 'Recommendation');
        lines.push(`- [${sev}] ${msg}`);
      });
    }

    if (hasEcIssues) {
      if (lines.length > 0) lines.push('');
      lines.push(L.ethicsAuthorNotesHeading || (isAr ? 'استفسارات وملاحظات أخلاقيات البحث والامتثال التحريري (للتحقق):' : 'Research Ethics & Publication Compliance Queries (Editorial Verification):'));
      lines.push('');
      ecFindings.forEach((ef) => {
        const q = isAr ? (ef.suggested_query_ar || ef.suggested_query_en || ef.message_ar || '') : (ef.suggested_query_en || ef.suggested_query_ar || ef.message_en || '');
        const sev = ef.severity === 'verification_required' ? (L.ethicsSevVerification || 'Verification Required') : (L.ethicsSevAdvisory || 'Advisory');
        lines.push(`- [${sev}] ${q}`);
      });
    }

    if (hasIiIssues) {
      if (lines.length > 0) lines.push('');
      lines.push(L.imageAuthorNotesHeading || (isAr ? 'ملاحظات فحص سلامة الصور والأشكال العلمية (للتحقق التحريري):' : 'Research Image Integrity Notes (Editorial Verification Required):'));
      lines.push('');
      iiFindings.forEach((iif) => {
        const clsLbl = L['imageClass_' + (iif.classification || '')] || (iif.classification || 'note');
        const q = isAr ? (iif.suggested_query_ar || iif.suggested_query_en || iif.message_ar || '') : (iif.suggested_query_en || iif.suggested_query_ar || iif.message_en || '');
        const ids = Array.isArray(iif.image_ids) ? iif.image_ids.join(', ') : '';
        lines.push(`- [${clsLbl}${ids ? ' | ' + ids : ''}] ${q}`);
      });
    }

    if (hasAcIssues) {
      if (lines.length > 0) lines.push('');
      lines.push(L.absAuthorNotesHeading || (isAr ? 'ملاحظات اتساق المستخلص مع متن المخطوطة:' : 'Abstract vs. Manuscript Consistency Notes:'));
      lines.push('');
      acFindings.forEach((acf) => {
        const act = isAr ? (acf.suggested_action_ar || acf.suggested_action_en || acf.message_ar || '') : (acf.suggested_action_en || acf.suggested_action_ar || acf.message_en || '');
        lines.push(`- [${acf.inconsistency_type || ''} | ${acf.confidence || ''}] ${act}`);
      });
    }

    const ms = report.manuscript_structure || {};
    const msFindings = ms.enabled && Array.isArray(ms.findings) ? ms.findings : [];
    if (msFindings.length > 0) {
      if (lines.length > 0) lines.push('');
      lines.push(L.strAuthorNotesHeading || (isAr ? 'ملاحظات بنية المخطوطة واكتمالها:' : 'Manuscript Structure & Completeness Notes:'));
      lines.push('');
      msFindings.forEach((msf) => {
        const msg = isAr ? (msf.message_ar || msf.message_en || '') : (msf.message_en || '');
        const loc = msf.heading ? `${msf.heading}: ` : '';
        lines.push(`- [${msf.severity || ''} | ${msf.code || ''}] ${loc}${msg}`);
      });
    }

    const tr = report.text_reuse || {};
    const trFindings = tr.enabled && Array.isArray(tr.findings) ? tr.findings : [];
    if (trFindings.length > 0) {
      if (lines.length > 0) lines.push('');
      lines.push(L.reuseAuthorNotesHeading || (isAr ? 'ملاحظات التكرار النصي والتشابه الداخلي (لتحسين الصياغة):' : 'Internal Text Reuse & Similarity Notes (Redundancy Review):'));
      lines.push('');
      trFindings.forEach((trf) => {
        const act = isAr ? (trf.suggested_action_ar || trf.suggested_action_en || trf.message_ar || '') : (trf.suggested_action_en || trf.suggested_action_ar || trf.message_en || '');
        const pct = trf.similarity ? trf.similarity.overall_similarity_pct : '';
        lines.push(`- [${trf.code || ''} | ${pct}%] ${act}`);
      });
    }

    const anom = report.bibliographic_anomalies || {};
    const anomFindings = anom.enabled && Array.isArray(anom.findings) ? anom.findings : [];
    if (anomFindings.length > 0) {
      if (lines.length > 0) lines.push('');
      lines.push(L.anomAuthorNotesHeading || (isAr ? 'ملاحظات توزيع الاستشهادات والأنماط الببليوغرافية (للمراجعة التحريرية):' : 'Editorial Citation & Bibliographic Pattern Notes (Domain Context Review):'));
      lines.push('');
      anomFindings.forEach((af) => {
        const rec = isAr ? (af.recommendation_ar || af.recommendation_en || af.message_ar || '') : (af.recommendation_en || af.recommendation_ar || af.message_en || '');
        lines.push(`- [${af.severity || ''} | ${af.code || ''}] ${rec}`);
      });
    }

    const ep = report.editorial_policy || {};
    const epFailed = [].concat(
      Array.isArray(ep.blocking_violations) ? ep.blocking_violations : [],
      Array.isArray(ep.warnings) ? ep.warnings : [],
      Array.isArray(ep.recommendations) ? ep.recommendations : []
    );
    if (ep.enabled && epFailed.length > 0) {
      if (lines.length > 0) lines.push('');
      lines.push(L.policyAuthorNotesHeading || (isAr ? 'ملاحظات الالتزام بسياسة المجلة المعتمدة:' : 'Journal Editorial Policy Compliance Notes:'));
      lines.push('');
      epFailed.forEach((pr) => {
        const act = isAr ? (pr.suggested_action_ar || pr.message_ar || pr.message_en || '') : (pr.suggested_action_en || pr.message_en || '');
        lines.push(`- [${pr.severity || ''} | ${pr.rule_key || ''}] ${act}`);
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
    const approvedIds = Object.keys(state.approvedFixes)
      .filter((k) => Boolean(state.approvedFixes[k]))
      .map((k) => parseInt(k, 10))
      .filter((n) => Number.isFinite(n) && n > 0);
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

      const payload = {
        submissionFileId: state.selectedFileId || (state.report.meta ? state.report.meta.submission_file_id : 0),
      };
      if (approvedIds.length > 0) {
        payload.approvedReferenceIndices = approvedIds;
      }

      const res = await fetch(`${cfg.apiBaseUrl}/${state.activeSubmissionId}/reference-checker/sync-citations`, {
        method: 'POST',
        credentials: 'same-origin',
        headers,
        body: JSON.stringify(payload),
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
    const notices = ver.editorial_notices || {};
    const doiDiag = ver.doi_diagnostics || {};
    const sug = ver.suggested_correction || {};
    const prov = ver.verification_provenance || {};
    const intelStatus = ver.intelligence_status || '';
    const intelLabel = intelStatus ? (L['intelStatus_' + intelStatus] || intelStatus) : '';

    const mainRow = `
      <tr class="rc-row ${status === 'suspicious' || doiDiag.is_duplicated_doi ? 'rc-row-suspicious' : ''}">
        <td class="rc-col-idx">${escapeHtml(idx)}</td>
        <td dir="${itemDir}">
          <div class="rc-ref-text">${escapeHtml(r.raw_text || '')}</div>
          <div class="rc-ref-sub">
            ${escapeHtml(reasonLabel(ver.reason_code))}
            ${r.doi ? ` &middot; <a href="https://doi.org/${encodeURIComponent(r.doi)}" target="_blank" rel="noopener noreferrer">${escapeHtml(r.doi)}</a>` : ''}
            ${!r.doi && ver.discovered_doi ? ` &middot; <span class="rc-badge rc-badge-doi-found">${escapeHtml(L.suggestedDoiBadge || 'Suggested DOI')}</span> <a href="https://doi.org/${encodeURIComponent(ver.discovered_doi)}" target="_blank" rel="noopener noreferrer">https://doi.org/${escapeHtml(ver.discovered_doi)}</a>` : ''}
            ${r.is_duplicate ? ` &middot; <span class="rc-badge rc-badge-duplicate">${escapeHtml(L.duplicateBadge || 'Duplicate')} #${escapeHtml(r.duplicate_of)}</span>` : ''}
            ${doiDiag.is_duplicated_doi ? ` &middot; <span class="rc-badge rc-badge-suspicious">${escapeHtml(L.badgeDuplicatedDoi || 'Duplicated DOI')}</span>` : ''}
            ${ver.url_status === 'broken' ? ` &middot; <span class="rc-badge rc-badge-suspicious">${escapeHtml(L.badgeBrokenUrl || 'Broken URL')}</span>` : ''}
            ${matched && matched.is_doaj ? ` &middot; <span class="rc-badge rc-badge-verified">${escapeHtml(L.badgeDoaj || 'DOAJ')}</span>` : ''}
            ${notices.has_erratum ? ` &middot; <span class="rc-badge rc-badge-uncited">${escapeHtml(L.badgeErratum || 'Erratum')}</span>` : (matched && matched.has_correction ? ` &middot; <span class="rc-badge rc-badge-uncited">${escapeHtml(L.badgeCorrection || 'Correction')}</span>` : '')}
            ${notices.has_expression_of_concern ? ` &middot; <span class="rc-badge rc-badge-suspicious">${escapeHtml(L.badgeExpressionOfConcern || 'Expression of Concern')}</span>` : ''}
            ${sug.has_suggestion ? ` &middot; <span class="rc-badge rc-badge-cited">${escapeHtml(L.badgeSuggestedFix || 'Suggested Fix')}</span>` : ''}
            ${r.enriched_source ? ` &middot; <span class="rc-badge rc-badge-cited">${escapeHtml(L.badgeEnriched || 'Embedded Meta')}: ${escapeHtml(r.enriched_source)}</span>` : ''}
          </div>
        </td>
        <td class="rc-col-status">
          <span class="rc-badge rc-badge-${escapeHtml(status)}">${escapeHtml(intelLabel || statusLabel(status))}</span>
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
      const corrob = Array.isArray(ver.corroborating_sources) && ver.corroborating_sources.length > 0
        ? `<div class="rc-ref-sub"><strong>${escapeHtml(L.corroboratingSourcesLabel || 'Corroborating sources:')}</strong> ${escapeHtml(ver.corroborating_sources.join(', '))}</div>`
        : '';
      const safeMatchedUrl = safeHttpUrl(matched.url);
      matchBlock = `
        <div class="rc-detail-block ${isAlert ? 'is-alert' : ''}">
          <div class="rc-detail-block__title">${escapeHtml(L.matchedRecord || 'Matched Record')} (${escapeHtml(ver.matched_source || '')})</div>
          <div>${safeMatchedUrl ? `<a href="${escapeHtml(safeMatchedUrl)}" target="_blank" rel="noopener noreferrer">${escapeHtml(matched.title)}</a>` : escapeHtml(matched.title)}${matched.year ? ` (${escapeHtml(matched.year)})` : ''}</div>
          ${mAuthors || matched.venue ? `<div class="rc-ref-sub">${escapeHtml(mAuthors)}${matched.venue ? ` &middot; ${escapeHtml(matched.venue)}` : ''}</div>` : ''}
          ${corrob}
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

    let fieldTableBlock = '';
    const fieldCmp = ver.field_comparison || null;
    if (fieldCmp && typeof fieldCmp === 'object') {
      const fieldOrder = ['title', 'authors', 'year', 'journal', 'volume', 'issue', 'pages', 'doi'];
      const fRows = fieldOrder
        .filter((fk) => fieldCmp[fk])
        .map((fk) => {
          const fc = fieldCmp[fk];
          const confPct = Math.round((fc.confidence || 0) * 100);
          return `<tr>
            <td><strong>${escapeHtml(fk)}</strong></td>
            <td>${escapeHtml(fc.parsed != null ? String(fc.parsed) : '—')}</td>
            <td>${escapeHtml(fc.official != null ? String(fc.official) : '—')}</td>
            <td>${escapeHtml(fc.status || '')} (${confPct}%)</td>
          </tr>`;
        })
        .join('');
      if (fRows) {
        fieldTableBlock = `
          <div class="rc-detail-block" style="grid-column:1 / -1">
            <div class="rc-detail-block__title">${escapeHtml(L.fieldComparisonTitle || 'Field-Level Comparison (8 Fields)')}</div>
            <table class="rc-pkp-table" style="font-size:11.5px;margin-top:4px">
              <thead><tr>
                <th style="width:90px">${escapeHtml(L.fieldColName || 'Field')}</th>
                <th>${escapeHtml(L.fieldColParsed || 'Manuscript')}</th>
                <th>${escapeHtml(L.fieldColOfficial || 'Official Source')}</th>
                <th style="width:155px">${escapeHtml(L.fieldColConfidence || 'Status / Confidence')}</th>
              </tr></thead>
              <tbody>${fRows}</tbody>
            </table>
          </div>
        `;
      }
    }

    let suggestionBlock = '';
    if (sug && sug.has_suggestion) {
      const refNumId = r.index != null ? Number(r.index) : Number(idx);
      const isChecked = Boolean(state.approvedFixes[String(refNumId)]);
      suggestionBlock = `
        <div class="rc-detail-block" style="grid-column:1 / -1">
          <div class="rc-detail-block__title">${escapeHtml(L.suggestedCorrectionTitle || 'Suggested Reference Correction (Requires Editorial Approval)')}</div>
          <div class="rc-ref-sub"><strong>${escapeHtml(L.beforeLabel || 'Original Preserved (Before):')}</strong> ${escapeHtml(sug.before || '')}</div>
          <div class="rc-ref-sub" style="margin-top:4px;color:#006e51"><strong>${escapeHtml(L.afterLabel || 'Suggested Update (After):')}</strong> ${escapeHtml(sug.after || '')}</div>
          <label class="rc-element-check" style="margin-top:6px">
            <input type="checkbox" data-rc-approve-fix="${escapeHtml(String(refNumId))}" ${isChecked ? 'checked' : ''}>
            <span>${escapeHtml(L.approveForSyncLabel || 'Approve this correction for OJS citation sync')}</span>
          </label>
        </div>
      `;
    }

    let provenanceBlock = '';
    const provItems = Array.isArray(prov.providers_queried) ? prov.providers_queried : [];
    if (provItems.length > 0) {
      const pList = provItems.map((p) => `${escapeHtml(p.source || '')} [${escapeHtml(p.outcome || '')}, HTTP ${escapeHtml(p.http_status || 0)}${p.cached ? ', cached' : ''}]`).join(' · ');
      const weightPct = Math.round((prov.source_reliability_weight || 0) * 100);
      provenanceBlock = `
        <div class="rc-detail-block" style="grid-column:1 / -1">
          <div class="rc-detail-block__title">${escapeHtml(L.provenanceTitle || 'Verification Provenance & Source Reliability')} (${weightPct}%)</div>
          <div class="rc-ref-sub">${pList}</div>
        </div>
      `;
    }

    const links = [];
    if (r.doi) {
      links.push(`<a href="https://doi.org/${encodeURIComponent(r.doi)}" target="_blank" rel="noopener noreferrer">${escapeHtml(L.openDoi || 'DOI')}: ${escapeHtml(r.doi)}</a>`);
    } else if (ver.discovered_doi) {
      links.push(`<a href="https://doi.org/${encodeURIComponent(ver.discovered_doi)}" target="_blank" rel="noopener noreferrer">${escapeHtml(L.suggestedDoiBadge || 'Suggested DOI')}: ${escapeHtml(ver.discovered_doi)}</a>`);
    }
    const scholarSafeUrl = safeHttpUrl(ver.google_scholar_url);
    if (scholarSafeUrl) {
      links.push(`<a href="${escapeHtml(scholarSafeUrl)}" target="_blank" rel="noopener noreferrer">${escapeHtml(L.scholarLink || 'Google Scholar')}</a>`);
    }
    const crossrefSafeUrl = safeHttpUrl(ver.crossref_search_url);
    if (crossrefSafeUrl) {
      links.push(`<a href="${escapeHtml(crossrefSafeUrl)}" target="_blank" rel="noopener noreferrer">${escapeHtml(L.crossrefLink || 'Crossref')}</a>`);
    }

    return mainRow + `
      <tr class="rc-detail-row">
        <td></td>
        <td colspan="4">
          <div class="rc-detail-grid">${matchBlock}${snippetsBlock}${fieldTableBlock}${suggestionBlock}${provenanceBlock}</div>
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
    const crFindings = Array.isArray(cr.findings) ? cr.findings : [];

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

    const findingsRowsHtml = crFindings.map((f) => {
      const sev = f.severity || 'advisory';
      const badgeCls = sev === 'deficiency' ? 'rc-badge-suspicious' : 'rc-badge-partial_match';
      const loc = f.location || {};
      const locStr = `${loc.section || 'body'}${typeof loc.paragraph_index === 'number' ? ` (P${loc.paragraph_index + 1})` : ''}`;
      const msg = isAr ? (f.message_ar || f.message_en || '') : (f.message_en || '');
      return `
        <tr class="rc-row ${sev === 'deficiency' ? 'rc-row-suspicious' : ''}">
          <td class="rc-col-status"><span class="rc-badge ${badgeCls}">${escapeHtml(sev)}</span><div class="rc-ref-sub">${escapeHtml(f.code || '')}</div></td>
          <td><div class="rc-ref-sub"><strong>${escapeHtml(elementTypeLabel(f.element_type))}</strong><br>${escapeHtml(locStr)}</div></td>
          <td>
            <div class="rc-ref-text">${escapeHtml(msg)}</div>
            ${f.evidence ? `<div class="rc-ref-sub">${escapeHtml(f.evidence)}</div>` : ''}
          </td>
        </tr>
      `;
    }).join('');
    const findingsPanelHtml = crFindings.length > 0
      ? `
        <div class="rc-panel" style="margin-bottom:12px">
          <div class="rc-pkp-tabs-bar"><strong style="color:#002C40">${escapeHtml(L.crossRefFindingsHeading || 'Evidence-Based Scientific Elements Audit Findings')} (${crFindings.length})</strong></div>
          <div class="rc-table-wrap"><table class="rc-pkp-table"><thead><tr><th class="rc-col-status">${escapeHtml(L.statColSeverity || 'Severity & Code')}</th><th style="width:175px">${escapeHtml(L.crossRefColLocation || 'Type & Location')}</th><th>${escapeHtml(L.statColFinding || 'Finding & Evidence')}</th></tr></thead><tbody>${findingsRowsHtml}</tbody></table></div>
        </div>
      `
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
      ${findingsPanelHtml}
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

  function contextStatusLabel(status) {
    return L['contextStatus_' + status] || status;
  }

  function contextConfidenceLabel(conf) {
    return L['contextConfidence_' + conf] || conf;
  }

  function contextBadgeClass(status) {
    if (status === 'topically_aligned') return 'rc-badge-verified';
    if (status === 'weakly_related') return 'rc-badge-partial_match';
    if (status === 'potentially_unrelated') return 'rc-badge-suspicious';
    return 'rc-badge-unverified';
  }

  function renderCitationContextPanelHtml(report) {
    const cc = report.citation_context || {};
    const ccSum = cc.summary || {};
    const occs = Array.isArray(cc.occurrences) ? cc.occurrences : [];
    const unsupported = Array.isArray(cc.unsupported_claims) ? cc.unsupported_claims : [];
    const conc = cc.repeated_and_concentrated || {};
    const concAlerts = Array.isArray(conc.alerts) ? conc.alerts : [];
    const q = state.contextSearch.trim().toLowerCase();

    const filteredOccs = occs.filter((o) => {
      const st = o.aggregate_topical_status || (o.topical_relevance && o.topical_relevance.status) || 'insufficient_metadata';
      if (state.contextFilter === 'potentially_unrelated' && st !== 'potentially_unrelated') return false;
      if (state.contextFilter === 'weakly_related' && st !== 'weakly_related') return false;
      if (state.contextFilter === 'topically_aligned' && st !== 'topically_aligned') return false;
      if (q) {
        const hay = [
          o.citation_marker || '',
          o.sentence_text || '',
          o.paragraph_text || '',
          (o.claim && o.claim.claim_type) || '',
        ].join(' ').toLowerCase();
        if (!hay.includes(q)) return false;
      }
      return true;
    });

    const ctxTab = (key, label, count) =>
      `<button type="button" class="rc-pkp-tab ${state.contextFilter === key ? 'is-active' : ''}" data-rc-ctx-filter="${escapeHtml(key)}">${escapeHtml(label)} <span class="rc-pkp-tab__count">${count}</span></button>`;

    const occRowsHtml = filteredOccs.map((o) => {
      const rowKey = String(o.occurrence_id || '');
      const isExp = Boolean(state.expandedContexts[rowKey]);
      const tr = o.topical_relevance || {};
      const ev = o.evidential_assessment || {};
      const cl = o.claim || {};
      const st = o.aggregate_topical_status || tr.status || 'insufficient_metadata';
      const scorePct = Math.round((tr.score || 0) * 100);
      const targets = Array.isArray(o.target_reference_numbers) && o.target_reference_numbers.length > 0
        ? o.target_reference_numbers.map((n) => `#${n}`).join(', ')
        : (L.filterOrphans || 'Orphan');

      const mainRow = `
        <tr class="rc-row ${st === 'potentially_unrelated' ? 'rc-row-suspicious' : ''}">
          <td class="rc-col-idx">
            <strong>${escapeHtml(o.citation_marker || '')}</strong>
            <div class="rc-ref-sub">${escapeHtml(o.citation_format || '')} &middot; ${escapeHtml(o.location || 'body')}</div>
          </td>
          <td>
            <div class="rc-ref-text">${escapeHtml(o.sentence_text || '')}</div>
            <div class="rc-ref-sub">${escapeHtml(cl.claim_type || 'general_statement')} &middot; ${escapeHtml(cl.claim_strength || '')}</div>
          </td>
          <td class="rc-col-el-loc">${escapeHtml(targets)}</td>
          <td class="rc-col-status">
            <span class="rc-badge ${contextBadgeClass(st)}">${escapeHtml(contextStatusLabel(st))}</span>
            <div class="rc-ref-sub">${scorePct}% &middot; ${escapeHtml(contextConfidenceLabel(tr.confidence || 'low'))}</div>
          </td>
          <td class="rc-col-actions">
            <button type="button" class="rc-pkp-btn--link" data-rc-ctx-toggle="${escapeHtml(rowKey)}">
              ${escapeHtml(isExp ? (L.detailsHide || 'Hide') : (L.detailsShow || 'Details'))}
            </button>
          </td>
        </tr>
      `;

      if (!isExp) return mainRow;

      const evidenceList = Array.isArray(ev.supporting_evidence)
        ? ev.supporting_evidence.map((item) => `<li>${escapeHtml(item)}</li>`).join('')
        : '';

      return mainRow + `
        <tr class="rc-detail-row">
          <td></td>
          <td colspan="4">
            <div class="rc-detail-grid">
              <div class="rc-detail-block">
                <div class="rc-detail-block__title">${escapeHtml(L.contextSurroundingParagraph || 'Surrounding Paragraph:')}</div>
                <div>${escapeHtml(o.paragraph_text || '')}</div>
                ${o.note_text ? `<div class="rc-ref-sub" style="margin-top:6px"><strong>${escapeHtml(o.note_type || 'note')}:</strong> ${escapeHtml(o.note_text)}</div>` : ''}
              </div>
              <div class="rc-detail-block ${st === 'potentially_unrelated' ? 'is-alert' : ''}">
                <div class="rc-detail-block__title">${escapeHtml(L.contextEvidenceLabel || 'Supporting Evidence & Epistemic Assessment:')}</div>
                <div><strong>${escapeHtml(tr.evidence_notes || '')}</strong></div>
                <div class="rc-ref-sub" style="margin-top:4px">${escapeHtml(ev.epistemic_note || '')}</div>
                ${evidenceList ? `<ul>${evidenceList}</ul>` : ''}
              </div>
            </div>
          </td>
        </tr>
      `;
    }).join('');

    const unsupportedBlock = unsupported.length > 0
      ? `<div class="rc-alert-box rc-alert-warn"><h4>${escapeHtml(L.contextUnsupportedHeading || 'Important scientific claims without citations')} (${unsupported.length})</h4><ul>${unsupported.map((uc) => `<li><strong>[${escapeHtml(uc.claim_type || '')} &middot; ${escapeHtml(contextConfidenceLabel(uc.confidence || 'medium'))}]</strong> ${escapeHtml(uc.sentence_text || '')}</li>`).join('')}</ul></div>`
      : '';

    const concBlock = concAlerts.length > 0
      ? `<div class="rc-alert-box rc-alert-warn"><h4>${escapeHtml(L.contextConcentrationHeading || 'Repetition & concentration alerts')} (${concAlerts.length})</h4><ul>${concAlerts.map((al) => `<li><strong>${escapeHtml(al.code || '')}</strong>: ${escapeHtml(al.detail || '')}</li>`).join('')}</ul></div>`
      : '';

    let contentHtml = '';
    if (state.contextFilter === 'unsupported') {
      contentHtml = unsupportedBlock || `<div class="rc-state-box" style="border:none">${escapeHtml(L.emptyFilter || 'No items.')}</div>`;
    } else if (state.contextFilter === 'concentration') {
      contentHtml = concBlock || `<div class="rc-state-box" style="border:none">${escapeHtml(L.emptyFilter || 'No items.')}</div>`;
    } else if (occs.length === 0) {
      contentHtml = `<div class="rc-state-box" style="border:none">${escapeHtml(L.contextNoOccurrences || 'No citation occurrences found.')}</div>`;
    } else if (filteredOccs.length > 0) {
      contentHtml = `
        <div class="rc-table-wrap">
          <table class="rc-pkp-table">
            <thead>
              <tr>
                <th style="width:125px">${escapeHtml(L.contextColMarker || 'Citation')}</th>
                <th>${escapeHtml(L.contextColSentence || 'Sentence & Scientific Claim')}</th>
                <th class="rc-col-el-loc">${escapeHtml(L.contextColTarget || 'Target Ref')}</th>
                <th class="rc-col-status">${escapeHtml(L.contextColRelevance || 'Topical Relevance')}</th>
                <th class="rc-col-actions">${escapeHtml(L.colActions || 'Actions')}</th>
              </tr>
            </thead>
            <tbody>${occRowsHtml}</tbody>
          </table>
        </div>
      `;
    } else {
      contentHtml = `<div class="rc-state-box" style="border:none">${escapeHtml(L.emptyFilter || 'No matching results.')}</div>`;
    }

    return `
      <div class="rc-alert-box" style="margin-bottom:12px">${escapeHtml(L.contextEpistemicNotice || '')}</div>
      <div class="rc-pkp-summary">
        <div class="rc-pkp-summary__item">
          <div class="rc-pkp-summary__label"><span class="rc-dot rc-dot-total"></span>${escapeHtml(L.contextKpiOccurrences || 'Occurrences')}</div>
          <div class="rc-pkp-summary__value">${ccSum.total_occurrences || 0}</div>
        </div>
        <div class="rc-pkp-summary__item">
          <div class="rc-pkp-summary__label"><span class="rc-dot rc-dot-verified"></span>${escapeHtml(L.contextKpiAligned || 'Aligned')}</div>
          <div class="rc-pkp-summary__value">${ccSum.topically_aligned_count || 0}</div>
        </div>
        <div class="rc-pkp-summary__item">
          <div class="rc-pkp-summary__label"><span class="rc-dot rc-dot-partial"></span>${escapeHtml(L.contextKpiWeak || 'Weakly Related')}</div>
          <div class="rc-pkp-summary__value">${ccSum.weakly_related_count || 0}</div>
        </div>
        <div class="rc-pkp-summary__item">
          <div class="rc-pkp-summary__label"><span class="rc-dot rc-dot-suspicious"></span>${escapeHtml(L.contextKpiUnrelated || 'Unrelated')}</div>
          <div class="rc-pkp-summary__value">${ccSum.potentially_unrelated_count || 0}</div>
        </div>
        <div class="rc-pkp-summary__item">
          <div class="rc-pkp-summary__label"><span class="rc-dot rc-dot-uncited"></span>${escapeHtml(L.contextKpiUnsupportedClaims || 'Unsupported Claims')}</div>
          <div class="rc-pkp-summary__value">${ccSum.unsupported_claims_count || 0}</div>
        </div>
        <div class="rc-pkp-summary__item">
          <div class="rc-pkp-summary__label"><span class="rc-dot ${(ccSum.concentration_alerts_count || 0) > 0 ? 'rc-dot-partial' : 'rc-dot-verified'}"></span>${escapeHtml(L.contextKpiConcentration || 'Concentration')}</div>
          <div class="rc-pkp-summary__value">${ccSum.concentration_alerts_count || 0}</div>
        </div>
      </div>
      ${state.contextFilter === 'all' ? unsupportedBlock + concBlock : ''}
      <div class="rc-panel">
        <div class="rc-pkp-tabs-bar">
          <div class="rc-pkp-tabs" role="tablist">
            ${ctxTab('all', L.contextFilterAll || 'All Occurrences', occs.length)}
            ${ctxTab('potentially_unrelated', L.contextFilterUnrelated || 'Unrelated', ccSum.potentially_unrelated_count || 0)}
            ${ctxTab('weakly_related', L.contextFilterWeak || 'Weakly Related', ccSum.weakly_related_count || 0)}
            ${ctxTab('topically_aligned', L.contextFilterAligned || 'Aligned', ccSum.topically_aligned_count || 0)}
            ${ctxTab('unsupported', L.contextFilterUnsupported || 'Unsupported Claims', unsupported.length)}
            ${ctxTab('concentration', L.contextFilterConcentration || 'Concentration', concAlerts.length)}
          </div>
          <div class="rc-tabs-search">
            <input type="search" class="rc-search" id="rcCtxSearchInput" placeholder="${escapeHtml(L.searchPlaceholder || 'Filter...')}" value="${escapeHtml(state.contextSearch)}">
          </div>
        </div>
        ${contentHtml}
      </div>
    `;
  }

  function formatStatLocation(loc) {
    if (!loc || typeof loc !== 'object') return 'body';
    const sec = loc.section || 'body';
    if (sec === 'table' && loc.table_index != null) {
      return `Table #${loc.table_index}`;
    }
    const pNum = loc.paragraph_index != null ? Number(loc.paragraph_index) + 1 : 1;
    const sNum = loc.sentence_index != null ? Number(loc.sentence_index) + 1 : 1;
    return `${sec} P${pNum}:S${sNum}`;
  }

  function renderStatisticalAuditPanelHtml(report) {
    const sa = report.statistical_audit || {};
    const saSum = sa.summary || {};
    const findings = Array.isArray(sa.findings) ? sa.findings : [];
    const tests = Array.isArray(sa.tests_identified) ? sa.tests_identified : [];
    const isAr = Boolean(cfg.isRtl);
    const discLabel = isAr ? (sa.discipline_label_ar || sa.discipline || '') : (sa.discipline_label_en || sa.discipline || '');
    const q = state.statSearch.trim().toLowerCase();

    const filtered = findings.filter((f) => {
      if (state.statFilter === 'deficiency' && f.severity !== 'deficiency') return false;
      if (state.statFilter === 'recommendation' && f.severity !== 'recommendation') return false;
      if (q) {
        const hay = [f.code || '', f.category || '', f.message_en || '', f.message_ar || '', f.evidence || ''].join(' ').toLowerCase();
        if (!hay.includes(q)) return false;
      }
      return true;
    });

    const stTab = (key, label, count) =>
      `<button type="button" class="rc-pkp-tab ${state.statFilter === key ? 'is-active' : ''}" data-rc-stat-filter="${escapeHtml(key)}">${escapeHtml(label)} <span class="rc-pkp-tab__count">${count}</span></button>`;

    const rowsHtml = filtered.map((f) => {
      const isDef = f.severity === 'deficiency';
      const msg = isAr ? (f.message_ar || f.message_en || '') : (f.message_en || f.message_ar || '');
      const sevLabel = isDef ? (L.statSeverityDeficiency || 'Mandatory Deficiency') : (L.statSeverityRecommendation || 'Optional Recommendation');
      return `
        <tr class="rc-row ${isDef ? 'rc-row-suspicious' : ''}">
          <td class="rc-col-status"><span class="rc-badge ${isDef ? 'rc-badge-suspicious' : 'rc-badge-partial_match'}">${escapeHtml(sevLabel)}</span></td>
          <td class="rc-col-el-type"><span class="rc-badge rc-badge-el-type">${escapeHtml(f.category || '')}</span></td>
          <td>
            <div class="rc-ref-text">${escapeHtml(msg)}</div>
            ${f.evidence ? `<div class="rc-ref-sub">${escapeHtml(f.evidence)}</div>` : ''}
          </td>
          <td class="rc-col-el-loc">${escapeHtml(formatStatLocation(f.location))}</td>
        </tr>
      `;
    }).join('');

    const tableHtml = !sa.is_statistical_manuscript && findings.length === 0
      ? `<div class="rc-state-box" style="border:none">${escapeHtml(L.statNonEmpiricalNote || 'No empirical statistical analysis detected.')}</div>`
      : (findings.length === 0
        ? `<div class="rc-state-box" style="border:none">${escapeHtml(L.statNoFindings || 'No statistical reporting deficiencies detected.')}</div>`
        : (filtered.length > 0
          ? `<div class="rc-table-wrap"><table class="rc-pkp-table"><thead><tr><th class="rc-col-status">${escapeHtml(L.statColSeverity || 'Severity')}</th><th class="rc-col-el-type">${escapeHtml(L.statColCategory || 'Category')}</th><th>${escapeHtml(L.statColFinding || 'Finding & Evidence')}</th><th class="rc-col-el-loc">${escapeHtml(L.statColLocation || 'Location')}</th></tr></thead><tbody>${rowsHtml}</tbody></table></div>`
          : `<div class="rc-state-box" style="border:none">${escapeHtml(L.emptyFilter || 'No matching results.')}</div>`));

    return `
      <div class="rc-alert-box" style="margin-bottom:12px">
        <strong>${escapeHtml(L.statDisciplineLabel || 'Applied Discipline Profile:')}</strong> ${escapeHtml(discLabel)}
        ${tests.length > 0 ? ` &middot; <strong>${escapeHtml(L.statKpiTests || 'Tests Identified')}:</strong> ${escapeHtml(tests.join(', '))}` : ''}
      </div>
      <div class="rc-pkp-summary">
        <div class="rc-pkp-summary__item">
          <div class="rc-pkp-summary__label"><span class="rc-dot rc-dot-total"></span>${escapeHtml(L.statKpiScore || 'Stat Integrity')}</div>
          <div class="rc-pkp-summary__value">${saSum.statistical_integrity_score != null ? saSum.statistical_integrity_score : 100}%</div>
        </div>
        <div class="rc-pkp-summary__item">
          <div class="rc-pkp-summary__label"><span class="rc-dot rc-dot-suspicious"></span>${escapeHtml(L.statKpiDeficiencies || 'Deficiencies')}</div>
          <div class="rc-pkp-summary__value">${saSum.deficiencies_count || 0}</div>
        </div>
        <div class="rc-pkp-summary__item">
          <div class="rc-pkp-summary__label"><span class="rc-dot rc-dot-partial"></span>${escapeHtml(L.statKpiRecommendations || 'Recommendations')}</div>
          <div class="rc-pkp-summary__value">${saSum.recommendations_count || 0}</div>
        </div>
        <div class="rc-pkp-summary__item">
          <div class="rc-pkp-summary__label"><span class="rc-dot rc-dot-verified"></span>${escapeHtml(L.statKpiTests || 'Tests')}</div>
          <div class="rc-pkp-summary__value">${tests.length}</div>
        </div>
      </div>
      <div class="rc-panel">
        <div class="rc-pkp-tabs-bar">
          <div class="rc-pkp-tabs" role="tablist">
            ${stTab('all', L.statFilterAll || 'All Findings', findings.length)}
            ${stTab('deficiency', L.statFilterDeficiencies || 'Deficiencies', saSum.deficiencies_count || 0)}
            ${stTab('recommendation', L.statFilterRecommendations || 'Recommendations', saSum.recommendations_count || 0)}
          </div>
          <div class="rc-tabs-search">
            <input type="search" class="rc-search" id="rcStatSearchInput" placeholder="${escapeHtml(L.searchPlaceholder || 'Filter...')}" value="${escapeHtml(state.statSearch)}">
          </div>
        </div>
        ${tableHtml}
      </div>
    `;
  }

  function renderEthicsCompliancePanelHtml(report) {
    const ec = report.ethics_compliance || {};
    const ecSum = ec.summary || {};
    const findings = Array.isArray(ec.findings) ? ec.findings : [];
    const decls = ec.declarations || {};
    const guidelines = ec.guidelines || {};
    const detectedGuides = Array.isArray(ec.guidelines_detected) ? ec.guidelines_detected : [];
    const isAr = Boolean(cfg.isRtl);
    const polLabel = isAr ? (ec.policy_label_ar || ec.policy || '') : (ec.policy_label_en || ec.policy || '');
    const discLabel = isAr ? (ec.discipline_label_ar || ec.discipline || '') : (ec.discipline_label_en || ec.discipline || '');
    const disclaimer = isAr ? (ec.editorial_disclaimer_ar || '') : (ec.editorial_disclaimer_en || '');
    const q = state.ethicsSearch.trim().toLowerCase();

    const filtered = findings.filter((f) => {
      if (state.ethicsFilter === 'verification' && f.severity !== 'verification_required') return false;
      if (state.ethicsFilter === 'advisory' && f.severity !== 'editorial_advisory') return false;
      if (state.ethicsFilter === 'conflicts' && f.category !== 'cross_section_conflict') return false;
      if (q) {
        const hay = [f.code || '', f.category || '', f.message_en || '', f.message_ar || '', f.suggested_query_en || '', f.suggested_query_ar || '', f.evidence || ''].join(' ').toLowerCase();
        if (!hay.includes(q)) return false;
      }
      return true;
    });

    const etTab = (key, label, count) =>
      `<button type="button" class="rc-pkp-tab ${state.ethicsFilter === key ? 'is-active' : ''}" data-rc-ethics-filter="${escapeHtml(key)}">${escapeHtml(label)} <span class="rc-pkp-tab__count">${count}</span></button>`;

    const findingsRowsHtml = filtered.map((f) => {
      const isVerif = f.severity === 'verification_required';
      const msg = isAr ? (f.message_ar || f.message_en || '') : (f.message_en || f.message_ar || '');
      const qry = isAr ? (f.suggested_query_ar || f.suggested_query_en || '') : (f.suggested_query_en || f.suggested_query_ar || '');
      const sevLabel = isVerif ? (L.ethicsSevVerification || 'Verification Required') : (L.ethicsSevAdvisory || 'Editorial Advisory');
      return `
        <tr class="rc-row ${isVerif ? 'rc-row-suspicious' : ''}">
          <td class="rc-col-status"><span class="rc-badge ${isVerif ? 'rc-badge-suspicious' : 'rc-badge-partial_match'}">${escapeHtml(sevLabel)}</span></td>
          <td class="rc-col-el-type"><span class="rc-badge rc-badge-el-type">${escapeHtml(f.category || '')}</span></td>
          <td>
            <div class="rc-ref-text">${escapeHtml(msg)}</div>
            ${qry ? `<div class="rc-match-note"><strong>${escapeHtml(L.ethicsColQuery || 'Suggested Author Query')}:</strong> ${escapeHtml(qry)}</div>` : ''}
            ${f.evidence ? `<div class="rc-ref-sub">${escapeHtml(f.evidence)}</div>` : ''}
          </td>
        </tr>
      `;
    }).join('');

    const findingsTableHtml = findings.length === 0
      ? `<div class="rc-state-box" style="border:none">${escapeHtml(L.ethicsNoFindings || 'No missing mandatory declarations or cross-section conflicts detected.')}</div>`
      : (filtered.length > 0
        ? `<div class="rc-table-wrap"><table class="rc-pkp-table"><thead><tr><th class="rc-col-status">${escapeHtml(L.statColSeverity || 'Severity')}</th><th class="rc-col-el-type">${escapeHtml(L.statColCategory || 'Category')}</th><th>${escapeHtml(L.ethicsColQuery || 'Finding & Suggested Author Query')}</th></tr></thead><tbody>${findingsRowsHtml}</tbody></table></div>`
        : `<div class="rc-state-box" style="border:none">${escapeHtml(L.emptyFilter || 'No matching results.')}</div>`);

    const declRowsHtml = Object.keys(decls).map((k) => {
      const d = decls[k] || {};
      const st = d.status || 'missing_evidence';
      const lbl = isAr ? (d.label_ar || k) : (d.label_en || k);
      const badgeClass = (st === 'present_complete' || st === 'exempt_or_negative')
        ? 'rc-badge-verified'
        : (st === 'conflicting' ? 'rc-badge-suspicious' : (st === 'present_incomplete' ? 'rc-badge-partial_match' : 'rc-badge-unverified'));
      return `
        <tr class="rc-row">
          <td><strong>${escapeHtml(lbl)}</strong></td>
          <td><span class="rc-badge rc-badge-el-type">${escapeHtml(d.policy_requirement || '')}</span></td>
          <td><span class="rc-badge ${badgeClass}">${escapeHtml(st)}</span></td>
          <td><div class="rc-ref-sub">${escapeHtml(d.excerpt || '—')}</div></td>
        </tr>
      `;
    }).join('');

    const guideCardsHtml = detectedGuides.map((gKey) => {
      const g = guidelines[gKey] || {};
      const sat = Array.isArray(g.satisfied_items) ? g.satisfied_items : [];
      const mis = Array.isArray(g.missing_items) ? g.missing_items : [];
      return `
        <div class="rc-alert-box" style="margin-bottom:8px">
          <div><strong>${escapeHtml(g.name || gKey)}</strong> &mdash; ${sat.length} satisfied, ${mis.length} missing</div>
          ${mis.length > 0 ? `<div class="rc-ref-sub">${escapeHtml(mis.map((m) => (isAr ? m.ar : m.en)).join(' | '))}</div>` : ''}
        </div>
      `;
    }).join('');

    return `
      <div class="rc-alert-box" style="margin-bottom:12px">
        <div><strong>${escapeHtml(L.ethicsPolicyLabel || 'Journal Policy:')}</strong> ${escapeHtml(polLabel)} &middot; <strong>${escapeHtml(L.statDisciplineLabel || 'Discipline:')}</strong> ${escapeHtml(discLabel)}</div>
        ${disclaimer ? `<div class="rc-ref-sub" style="margin-top:4px">${escapeHtml(disclaimer)}</div>` : ''}
      </div>
      <div class="rc-pkp-summary">
        <div class="rc-pkp-summary__item">
          <div class="rc-pkp-summary__label"><span class="rc-dot rc-dot-total"></span>${escapeHtml(L.ethicsKpiScore || 'Compliance Score')}</div>
          <div class="rc-pkp-summary__value">${ecSum.compliance_score != null ? ecSum.compliance_score : 100}%</div>
        </div>
        <div class="rc-pkp-summary__item">
          <div class="rc-pkp-summary__label"><span class="rc-dot rc-dot-suspicious"></span>${escapeHtml(L.ethicsKpiVerification || 'Verification Required')}</div>
          <div class="rc-pkp-summary__value">${ecSum.verification_required_count || 0}</div>
        </div>
        <div class="rc-pkp-summary__item">
          <div class="rc-pkp-summary__label"><span class="rc-dot rc-dot-partial"></span>${escapeHtml(L.ethicsKpiAdvisory || 'Advisories')}</div>
          <div class="rc-pkp-summary__value">${ecSum.advisory_count || 0}</div>
        </div>
        <div class="rc-pkp-summary__item">
          <div class="rc-pkp-summary__label"><span class="rc-dot rc-dot-unverified"></span>${escapeHtml(L.ethicsKpiConflicts || 'Conflicts')}</div>
          <div class="rc-pkp-summary__value">${ecSum.conflicts_count || 0}</div>
        </div>
        <div class="rc-pkp-summary__item">
          <div class="rc-pkp-summary__label"><span class="rc-dot rc-dot-verified"></span>${escapeHtml(L.ethicsKpiGuidelines || 'Guidelines')}</div>
          <div class="rc-pkp-summary__value">${detectedGuides.length}</div>
        </div>
      </div>
      ${guideCardsHtml ? `<div style="margin-bottom:12px"><h4 style="margin:0 0 6px 0">${escapeHtml(L.ethicsGuidelinesHeading || 'Reporting Guidelines')}</h4>${guideCardsHtml}</div>` : ''}
      <div class="rc-panel" style="margin-bottom:14px">
        <div class="rc-pkp-tabs-bar">
          <div class="rc-pkp-tabs" role="tablist">
            ${etTab('all', L.ethicsFilterAll || 'All Findings', findings.length)}
            ${etTab('verification', L.ethicsFilterVerification || 'Verification Required', ecSum.verification_required_count || 0)}
            ${etTab('advisory', L.ethicsFilterAdvisory || 'Advisories', ecSum.advisory_count || 0)}
            ${etTab('conflicts', L.ethicsFilterConflicts || 'Conflicts', ecSum.conflicts_count || 0)}
          </div>
          <div class="rc-tabs-search">
            <input type="search" class="rc-search" id="rcEthicsSearchInput" placeholder="${escapeHtml(L.searchPlaceholder || 'Filter...')}" value="${escapeHtml(state.ethicsSearch)}">
          </div>
        </div>
        ${findingsTableHtml}
      </div>
      <div class="rc-panel">
        <div style="padding:10px 14px;border-bottom:1px solid #d5d8dc;font-weight:700">${escapeHtml(L.ethicsMatrixHeading || '10-Item Checklist Matrix')}</div>
        <div class="rc-table-wrap">
          <table class="rc-pkp-table">
            <thead><tr><th>${escapeHtml(L.ethicsColItem || 'Item')}</th><th>${escapeHtml(L.ethicsColPolicy || 'Policy')}</th><th>${escapeHtml(L.ethicsColStatus || 'Status')}</th><th>${escapeHtml(L.ethicsColEvidence || 'Evidence')}</th></tr></thead>
            <tbody>${declRowsHtml}</tbody>
          </table>
        </div>
      </div>
    `;
  }

  function renderImageIntegrityPanelHtml(report) {
    const ii = report.image_integrity || {};
    const iiSum = ii.summary || {};
    const findings = Array.isArray(ii.findings) ? ii.findings : [];
    const images = Array.isArray(ii.images) ? ii.images : [];
    const isAr = Boolean(cfg.isRtl);
    const disc = isAr ? (ii.editorial_disclaimer_ar || '') : (ii.editorial_disclaimer_en || '');
    const q = state.imageSearch.trim().toLowerCase();

    const filtered = findings.filter((f) => {
      if (state.imageFilter === 'exact' && f.classification !== 'exact_duplication') return false;
      if (state.imageFilter === 'potential' && f.classification !== 'potential_duplication') return false;
      if (state.imageFilter === 'inconclusive' && f.classification !== 'inconclusive') return false;
      if (state.imageFilter === 'meta' && f.classification !== 'metadata_caption_note') return false;
      if (q) {
        const hay = [f.code || '', f.classification || '', (f.image_ids || []).join(' '), f.message_en || '', f.message_ar || ''].join(' ').toLowerCase();
        if (!hay.includes(q)) return false;
      }
      return true;
    });

    const imTab = (key, label, count) =>
      `<button type="button" class="rc-pkp-tab ${state.imageFilter === key ? 'is-active' : ''}" data-rc-image-filter="${escapeHtml(key)}">${escapeHtml(label)} <span class="rc-pkp-tab__count">${count}</span></button>`;

    const findingsRowsHtml = filtered.map((f) => {
      const cls = f.classification || 'inconclusive';
      const badgeCls = (cls === 'exact_duplication' || cls === 'potential_duplication')
        ? 'rc-badge-suspicious'
        : (cls === 'inconclusive' ? 'rc-badge-partial_match' : 'rc-badge-el-type');
      const clsLabel = L['imageClass_' + cls] || cls;
      const msg = isAr ? (f.message_ar || f.message_en || '') : (f.message_en || f.message_ar || '');
      const qry = isAr ? (f.suggested_query_ar || f.suggested_query_en || '') : (f.suggested_query_en || f.suggested_query_ar || '');
      const safeEvImg = safeImageDataUri(f.annotated_evidence_data_uri);
      const evImg = safeEvImg
        ? `<div style="margin-top:8px"><div class="rc-ref-sub" style="margin-bottom:4px">${escapeHtml(L.imageEvidenceLabel || 'Annotated Evidence:')}</div><img src="${escapeHtml(safeEvImg)}" alt="Annotated evidence" style="max-width:100%;max-height:280px;border:1px solid #d5d8dc;border-radius:2px"></div>`
        : '';
      return `
        <tr class="rc-row ${(cls === 'exact_duplication' || cls === 'potential_duplication') ? 'rc-row-suspicious' : ''}">
          <td class="rc-col-status"><span class="rc-badge ${badgeCls}">${escapeHtml(clsLabel)}</span></td>
          <td class="rc-col-el-type">${escapeHtml((f.image_ids || []).join(', ') || '—')}</td>
          <td>
            <div class="rc-ref-text">${escapeHtml(msg)}</div>
            ${qry ? `<div class="rc-match-note"><strong>${escapeHtml(L.ethicsColQuery || 'Author Query')}:</strong> ${escapeHtml(qry)}</div>` : ''}
            ${evImg}
          </td>
        </tr>
      `;
    }).join('');

    const findingsHtml = images.length === 0 && findings.length === 0
      ? `<div class="rc-state-box" style="border:none">${escapeHtml(L.imageNoneExtracted || 'No embedded images extracted.')}</div>`
      : (findings.length === 0
        ? `<div class="rc-state-box" style="border:none">${escapeHtml(L.imageNoFindings || 'No image duplication issues detected.')}</div>`
        : (filtered.length > 0
          ? `<div class="rc-table-wrap"><table class="rc-pkp-table"><thead><tr><th class="rc-col-status">${escapeHtml(L.statColSeverity || 'Classification')}</th><th class="rc-col-el-type">${escapeHtml(L.crossRefColNumber || 'Images')}</th><th>${escapeHtml(L.statColFinding || 'Finding & Annotated Evidence')}</th></tr></thead><tbody>${findingsRowsHtml}</tbody></table></div>`
          : `<div class="rc-state-box" style="border:none">${escapeHtml(L.emptyFilter || 'No matching results.')}</div>`));

    const invRowsHtml = images.map((im) => {
      const h = im.hashes || {};
      const m = im.metadata || {};
      const cap = im.caption_link && im.caption_link.caption ? im.caption_link.caption : '';
      const safeThumb = safeImageDataUri(im.original_preview_data_uri);
      const thumb = safeThumb
        ? `<img src="${escapeHtml(safeThumb)}" alt="${escapeHtml(im.image_id || '')}" style="max-width:68px;max-height:68px;border:1px solid #d5d8dc">`
        : '—';
      return `
        <tr class="rc-row">
          <td>${thumb}</td>
          <td><strong>${escapeHtml(im.image_id || '')}</strong><div class="rc-ref-sub">${escapeHtml(im.source_path || '')}</div></td>
          <td>${escapeHtml((im.width || 0) + '×' + (im.height || 0) + ' px')}<div class="rc-ref-sub">${escapeHtml(im.mime || '')}</div></td>
          <td class="rc-ref-sub">pHash: <code>${escapeHtml(h.phash || '—')}</code><br>dHash: <code>${escapeHtml(h.dhash || '—')}</code><br>SHA: <code>${escapeHtml((im.sha256 || '').slice(0, 12))}</code></td>
          <td class="rc-ref-sub">${escapeHtml(m.software ? ('SW: ' + m.software) : '—')}${cap ? `<br>${escapeHtml(cap.slice(0, 80))}` : ''}</td>
        </tr>
      `;
    }).join('');

    return `
      ${disc ? `<div class="rc-alert-box" style="margin-bottom:12px">${escapeHtml(disc)}</div>` : ''}
      <div class="rc-pkp-summary">
        <div class="rc-pkp-summary__item">
          <div class="rc-pkp-summary__label"><span class="rc-dot rc-dot-total"></span>${escapeHtml(L.imageKpiScore || 'Image Score')}</div>
          <div class="rc-pkp-summary__value">${iiSum.image_integrity_score != null ? iiSum.image_integrity_score : 100}%</div>
        </div>
        <div class="rc-pkp-summary__item">
          <div class="rc-pkp-summary__label"><span class="rc-dot rc-dot-verified"></span>${escapeHtml(L.imageKpiAnalyzed || 'Analyzed')}</div>
          <div class="rc-pkp-summary__value">${iiSum.images_analyzed || 0}</div>
        </div>
        <div class="rc-pkp-summary__item">
          <div class="rc-pkp-summary__label"><span class="rc-dot rc-dot-suspicious"></span>${escapeHtml(L.imageKpiExact || 'Exact Dup')}</div>
          <div class="rc-pkp-summary__value">${iiSum.exact_duplicates_count || 0}</div>
        </div>
        <div class="rc-pkp-summary__item">
          <div class="rc-pkp-summary__label"><span class="rc-dot rc-dot-partial"></span>${escapeHtml(L.imageKpiPotential || 'Potential Dup')}</div>
          <div class="rc-pkp-summary__value">${iiSum.potential_duplicates_count || 0}</div>
        </div>
        <div class="rc-pkp-summary__item">
          <div class="rc-pkp-summary__label"><span class="rc-dot rc-dot-unverified"></span>${escapeHtml(L.imageKpiInconclusive || 'Inconclusive / Notes')}</div>
          <div class="rc-pkp-summary__value">${(iiSum.inconclusive_count || 0) + (iiSum.metadata_caption_notes_count || 0)}</div>
        </div>
      </div>
      <div class="rc-panel" style="margin-bottom:14px">
        <div class="rc-pkp-tabs-bar">
          <div class="rc-pkp-tabs" role="tablist">
            ${imTab('all', L.imageFilterAll || 'All Findings', findings.length)}
            ${imTab('exact', L.imageFilterExact || 'Exact', iiSum.exact_duplicates_count || 0)}
            ${imTab('potential', L.imageFilterPotential || 'Potential', iiSum.potential_duplicates_count || 0)}
            ${imTab('inconclusive', L.imageFilterInconclusive || 'Inconclusive', iiSum.inconclusive_count || 0)}
            ${imTab('meta', L.imageFilterMeta || 'Meta/Caption', iiSum.metadata_caption_notes_count || 0)}
          </div>
          <div class="rc-tabs-search">
            <input type="search" class="rc-search" id="rcImageSearchInput" placeholder="${escapeHtml(L.searchPlaceholder || 'Filter...')}" value="${escapeHtml(state.imageSearch)}">
          </div>
        </div>
        ${findingsHtml}
      </div>
      ${images.length > 0 ? `<div class="rc-panel"><div style="padding:10px 14px;border-bottom:1px solid #d5d8dc;font-weight:700">${escapeHtml(L.imageInventoryHeading || 'Extracted Image Inventory')}</div><div class="rc-table-wrap"><table class="rc-pkp-table"><thead><tr><th>Preview</th><th>Image ID</th><th>Dimensions</th><th>Hashes</th><th>Metadata & Caption</th></tr></thead><tbody>${invRowsHtml}</tbody></table></div></div>` : ''}
    `;
  }

  function renderAbstractConsistencyPanelHtml(report) {
    const ac = report.abstract_consistency || {};
    const acSum = ac.summary || {};
    const findings = Array.isArray(ac.findings) ? ac.findings : [];
    const isAr = Boolean(cfg.isRtl);
    const disc = isAr ? (ac.editorial_disclaimer_ar || '') : (ac.editorial_disclaimer_en || '');
    const q = state.abstractSearch.trim().toLowerCase();

    const filtered = findings.filter((f) => {
      if (state.abstractFilter === 'major' && f.severity !== 'major_discrepancy') return false;
      if (state.abstractFilter === 'verification' && f.severity !== 'verification_needed') return false;
      if (state.abstractFilter === 'advisory' && f.severity !== 'advisory') return false;
      if (q) {
        const aEx = (f.abstract_location && f.abstract_location.excerpt) || '';
        const mEx = (f.manuscript_location && f.manuscript_location.excerpt) || '';
        const hay = [f.code || '', f.inconsistency_type || '', f.message_en || '', f.message_ar || '', aEx, mEx].join(' ').toLowerCase();
        if (!hay.includes(q)) return false;
      }
      return true;
    });

    const abTab = (key, label, count) =>
      `<button type="button" class="rc-pkp-tab ${state.abstractFilter === key ? 'is-active' : ''}" data-rc-abs-filter="${escapeHtml(key)}">${escapeHtml(label)} <span class="rc-pkp-tab__count">${count}</span></button>`;

    const rowsHtml = filtered.map((f) => {
      const sev = f.severity || 'advisory';
      const badgeCls = sev === 'major_discrepancy' ? 'rc-badge-suspicious' : (sev === 'verification_needed' ? 'rc-badge-partial_match' : 'rc-badge-el-type');
      const msg = isAr ? (f.message_ar || f.message_en || '') : (f.message_en || f.message_ar || '');
      const act = isAr ? (f.suggested_action_ar || f.suggested_action_en || '') : (f.suggested_action_en || f.suggested_action_ar || '');
      const aLoc = f.abstract_location || {};
      const mLoc = f.manuscript_location || {};
      return `
        <tr class="rc-row ${sev === 'major_discrepancy' ? 'rc-row-suspicious' : ''}">
          <td class="rc-col-status"><span class="rc-badge ${badgeCls}">${escapeHtml(f.inconsistency_type || '')}</span><div class="rc-ref-sub">${escapeHtml(f.confidence || '')}</div></td>
          <td><div class="rc-ref-sub"><strong>${escapeHtml(aLoc.section || aLoc.subsection || 'abstract')} (P${(aLoc.paragraph_index || 0) + 1}:S${(aLoc.sentence_index || 0) + 1})</strong><br>${escapeHtml(aLoc.excerpt || '—')}</div></td>
          <td><div class="rc-ref-sub"><strong>${escapeHtml(mLoc.section || 'body')} (P${(mLoc.paragraph_index || 0) + 1}:S${(mLoc.sentence_index || 0) + 1})</strong><br>${escapeHtml(mLoc.excerpt || '—')}</div></td>
          <td>
            <div class="rc-ref-text">${escapeHtml(msg)}</div>
            ${act ? `<div class="rc-match-note"><strong>${escapeHtml(L.absColAction || 'Suggested Action')}:</strong> ${escapeHtml(act)}</div>` : ''}
          </td>
        </tr>
      `;
    }).join('');

    const tableHtml = findings.length === 0
      ? `<div class="rc-state-box" style="border:none">${escapeHtml(L.absNoFindings || 'No Abstract vs. Manuscript discrepancies detected.')}</div>`
      : (filtered.length > 0
        ? `<div class="rc-table-wrap"><table class="rc-pkp-table"><thead><tr><th class="rc-col-status">${escapeHtml(L.statColCategory || 'Type & Confidence')}</th><th style="width:190px">${escapeHtml(L.absColAbstractLoc || 'Abstract Location')}</th><th style="width:190px">${escapeHtml(L.absColBodyLoc || 'Manuscript Location')}</th><th>${escapeHtml(L.statColFinding || 'Details & Action')}</th></tr></thead><tbody>${rowsHtml}</tbody></table></div>`
        : `<div class="rc-state-box" style="border:none">${escapeHtml(L.emptyFilter || 'No matching results.')}</div>`);

    return `
      <div class="rc-alert-box" style="margin-bottom:12px">
        <div><strong>Abstract Type:</strong> ${escapeHtml(ac.abstract_type || 'not_found')}</div>
        ${disc ? `<div class="rc-ref-sub" style="margin-top:4px">${escapeHtml(disc)}</div>` : ''}
      </div>
      <div class="rc-pkp-summary">
        <div class="rc-pkp-summary__item">
          <div class="rc-pkp-summary__label"><span class="rc-dot rc-dot-total"></span>${escapeHtml(L.absKpiScore || 'Abstract Score')}</div>
          <div class="rc-pkp-summary__value">${acSum.consistency_score != null ? acSum.consistency_score : 100}%</div>
        </div>
        <div class="rc-pkp-summary__item">
          <div class="rc-pkp-summary__label"><span class="rc-dot rc-dot-suspicious"></span>${escapeHtml(L.absKpiMajor || 'Major Discrepancies')}</div>
          <div class="rc-pkp-summary__value">${acSum.major_discrepancies_count || 0}</div>
        </div>
        <div class="rc-pkp-summary__item">
          <div class="rc-pkp-summary__label"><span class="rc-dot rc-dot-partial"></span>${escapeHtml(L.absKpiVerif || 'Verification Needed')}</div>
          <div class="rc-pkp-summary__value">${acSum.verification_needed_count || 0}</div>
        </div>
        <div class="rc-pkp-summary__item">
          <div class="rc-pkp-summary__label"><span class="rc-dot rc-dot-unverified"></span>${escapeHtml(L.absKpiAdvisory || 'Advisories')}</div>
          <div class="rc-pkp-summary__value">${acSum.advisory_count || 0}</div>
        </div>
      </div>
      <div class="rc-panel">
        <div class="rc-pkp-tabs-bar">
          <div class="rc-pkp-tabs" role="tablist">
            ${abTab('all', L.absFilterAll || 'All', findings.length)}
            ${abTab('major', L.absFilterMajor || 'Major', acSum.major_discrepancies_count || 0)}
            ${abTab('verification', L.absFilterVerif || 'Verification', acSum.verification_needed_count || 0)}
            ${abTab('advisory', L.absFilterAdvisory || 'Advisories', acSum.advisory_count || 0)}
          </div>
          <div class="rc-tabs-search">
            <input type="search" class="rc-search" id="rcAbsSearchInput" placeholder="${escapeHtml(L.searchPlaceholder || 'Filter...')}" value="${escapeHtml(state.abstractSearch)}">
          </div>
        </div>
        ${tableHtml}
      </div>
    `;
  }

  function renderStructurePanelHtml(report) {
    const ms = report.manuscript_structure || {};
    const msSum = ms.summary || {};
    const findings = Array.isArray(ms.findings) ? ms.findings : [];
    const outline = Array.isArray(ms.outline) ? ms.outline : [];
    const absInfo = ms.abstract_analysis || {};
    const kwInfo = ms.keywords_analysis || {};

    const discLabel = isAr ? (ms.discipline_label_ar || ms.discipline || '') : (ms.discipline_label_en || ms.discipline || '');
    const q = state.structureSearch.trim().toLowerCase();
    const filtered = findings.filter((f) => {
      if (state.structureFilter === 'deficiencies' && f.severity !== 'deficiency') return false;
      if (state.structureFilter === 'advisories' && f.severity !== 'advisory') return false;
      if (q) {
        const hay = [f.code, f.category, f.heading, f.message_en, f.message_ar].join(' ').toLowerCase();
        if (!hay.includes(q)) return false;
      }
      return true;
    });

    const stTab = (key, label, cnt) => `<button type="button" class="rc-pkp-tab ${state.structureFilter === key ? 'is-active' : ''}" data-rc-str-filter="${key}">${escapeHtml(label)} <span class="rc-pkp-tab__count">${cnt}</span></button>`;

    const rowsHtml = filtered.map((f) => {
      const sev = f.severity || 'advisory';
      const badgeCls = sev === 'deficiency' ? 'rc-badge-suspicious' : 'rc-badge-partial_match';
      const msg = isAr ? (f.message_ar || f.message_en || '') : (f.message_en || '');
      const loc = `${f.heading || (isAr ? 'عام' : 'Document')}${typeof f.paragraph_index === 'number' && f.paragraph_index >= 0 ? ` (P${f.paragraph_index + 1})` : ''}`;
      return `
        <tr class="rc-row ${sev === 'deficiency' ? 'rc-row-suspicious' : ''}">
          <td class="rc-col-status"><span class="rc-badge ${badgeCls}">${escapeHtml(sev)}</span><div class="rc-ref-sub">${escapeHtml(f.code || '')} &middot; ${escapeHtml(f.confidence || '')}</div></td>
          <td><div class="rc-ref-sub">${escapeHtml(loc)}</div></td>
          <td><div class="rc-ref-text">${escapeHtml(msg)}</div></td>
        </tr>
      `;
    }).join('');

    const tableHtml = findings.length === 0
      ? `<div class="rc-state-box" style="border:none">${escapeHtml(L.strNoFindings || 'Manuscript structure is complete and adheres to the configured discipline profile.')}</div>`
      : (filtered.length > 0
        ? `<div class="rc-table-wrap"><table class="rc-pkp-table"><thead><tr><th class="rc-col-status">${escapeHtml(L.statColCategory || 'Severity & Code')}</th><th style="width:200px">${escapeHtml(L.absColBodyLoc || 'Section / Location')}</th><th>${escapeHtml(L.statColFinding || 'Finding')}</th></tr></thead><tbody>${rowsHtml}</tbody></table></div>`
        : `<div class="rc-state-box" style="border:none">${escapeHtml(L.emptyFilter || 'No matching results.')}</div>`);

    const outlineRowsHtml = outline.map((ol) => {
      const lvl = Math.max(1, Number(ol.level || 1));
      const indent = (lvl - 1) * 14;
      const types = Array.isArray(ol.canonical_types) && ol.canonical_types.length > 0 ? ol.canonical_types.join(', ') : '—';
      return `
        <tr class="rc-row">
          <td style="width:55px;text-align:center"><strong>H${lvl}</strong></td>
          <td style="padding-inline-start:${10 + indent}px"><div class="rc-ref-text">${escapeHtml(ol.raw_heading || '')}</div></td>
          <td><span class="rc-badge rc-badge-neutral">${escapeHtml(types)}</span></td>
          <td style="width:85px;text-align:center">${Number(ol.total_word_count || 0)}</td>
        </tr>
      `;
    }).join('');

    return `
      <div class="rc-alert-box" style="margin-bottom:12px">
        <div><strong>${escapeHtml(discLabel)}</strong> &middot; <code>${escapeHtml(ms.template || 'auto_by_discipline')}</code> &middot; Abstract: ${escapeHtml(absInfo.type || 'not_found')} (${Number(absInfo.word_count || 0)}w) &middot; Keywords: ${Number(kwInfo.count || 0)}</div>
      </div>
      <div class="rc-pkp-summary">
        <div class="rc-pkp-summary__item">
          <div class="rc-pkp-summary__label"><span class="rc-dot rc-dot-total"></span>${escapeHtml(L.strKpiScore || 'Completeness')}</div>
          <div class="rc-pkp-summary__value">${msSum.completeness_score != null ? msSum.completeness_score : 100}%</div>
        </div>
        <div class="rc-pkp-summary__item">
          <div class="rc-pkp-summary__label"><span class="rc-dot rc-dot-verified"></span>${escapeHtml(L.strKpiSections || 'Top Sections')}</div>
          <div class="rc-pkp-summary__value">${msSum.sections_count || 0}</div>
        </div>
        <div class="rc-pkp-summary__item">
          <div class="rc-pkp-summary__label"><span class="rc-dot rc-dot-unverified"></span>${escapeHtml(L.strKpiSubsections || 'Subsections')}</div>
          <div class="rc-pkp-summary__value">${msSum.subsections_count || 0}</div>
        </div>
        <div class="rc-pkp-summary__item">
          <div class="rc-pkp-summary__label"><span class="rc-dot rc-dot-suspicious"></span>${escapeHtml(L.strKpiDeficiencies || 'Deficiencies')}</div>
          <div class="rc-pkp-summary__value">${msSum.deficiencies_count || 0}</div>
        </div>
        <div class="rc-pkp-summary__item">
          <div class="rc-pkp-summary__label"><span class="rc-dot rc-dot-partial"></span>${escapeHtml(L.strKpiAdvisories || 'Advisories')}</div>
          <div class="rc-pkp-summary__value">${msSum.advisories_count || 0}</div>
        </div>
      </div>
      <div class="rc-panel">
        <div class="rc-pkp-tabs-bar">
          <div class="rc-pkp-tabs" role="tablist">
            ${stTab('all', L.strFilterAll || 'All', findings.length)}
            ${stTab('deficiencies', L.strFilterDeficiencies || 'Deficiencies', msSum.deficiencies_count || 0)}
            ${stTab('advisories', L.strFilterAdvisories || 'Advisories', msSum.advisories_count || 0)}
          </div>
          <div class="rc-tabs-search">
            <input type="search" class="rc-search" id="rcStrSearchInput" placeholder="${escapeHtml(L.searchPlaceholder || 'Filter...')}" value="${escapeHtml(state.structureSearch)}">
          </div>
        </div>
        ${tableHtml}
      </div>
      ${outlineRowsHtml ? `
        <div class="rc-panel" style="margin-top:12px">
          <div class="rc-pkp-tabs-bar"><strong style="color:#002C40">${escapeHtml(L.strOutlineHeading || 'Detected Manuscript Outline')}</strong></div>
          <div class="rc-table-wrap"><table class="rc-pkp-table"><thead><tr><th style="width:55px">Lvl</th><th>Heading</th><th style="width:170px">Mapped Section</th><th style="width:85px">Words</th></tr></thead><tbody>${outlineRowsHtml}</tbody></table></div>
        </div>
      ` : ''}
    `;
  }

  function renderTextReusePanelHtml(report) {
    const tr = report.text_reuse || {};
    const trSum = tr.summary || {};
    const findings = Array.isArray(tr.findings) ? tr.findings : [];
    const ver = tr.version_comparison || {};
    const disclaimer = isAr ? (tr.editorial_disclaimer_ar || L.reuseDisclaimer || '') : (tr.editorial_disclaimer_en || L.reuseDisclaimer || '');

    const q = state.reuseSearch.trim().toLowerCase();
    const filtered = findings.filter((f) => {
      if (state.reuseFilter === 'review' && f.severity !== 'review_recommended') return false;
      if (state.reuseFilter === 'advisory' && f.severity !== 'advisory') return false;
      if (state.reuseFilter === 'version' && f.category !== 'version_comparison') return false;
      if (q) {
        const hay = [f.code, f.category, f.source_excerpt, f.matched_excerpt, f.message_en, f.message_ar].join(' ').toLowerCase();
        if (!hay.includes(q)) return false;
      }
      return true;
    });

    const rtTab = (key, label, cnt) => `<button type="button" class="rc-pkp-tab ${state.reuseFilter === key ? 'is-active' : ''}" data-rc-reuse-filter="${key}">${escapeHtml(label)} <span class="rc-pkp-tab__count">${cnt}</span></button>`;

    const rowsHtml = filtered.map((f) => {
      const sim = f.similarity || {};
      const sev = f.severity || 'advisory';
      const badgeCls = sev === 'review_recommended' ? 'rc-badge-suspicious' : 'rc-badge-partial_match';
      const sLoc = f.source_location || {};
      const mLoc = f.matched_location || {};
      const sTxt = `${sLoc.section || 'body'} P${(sLoc.paragraph_index || 0) + 1}`;
      const mTxt = `${mLoc.section || 'body'} P${(mLoc.paragraph_index || 0) + 1}`;
      const msg = isAr ? (f.message_ar || f.message_en || '') : (f.message_en || '');
      const metricsLine = `Exact ${sim.exact_pct || 0}% &middot; N-gram ${sim.ngram_pct || 0}% &middot; TF-IDF ${sim.tfidf_pct || 0}% &middot; Jaccard ${sim.jaccard_pct || 0}%${sim.semantic_pct != null ? ` &middot; Semantic ${sim.semantic_pct}%` : ''}`;
      return `
        <tr class="rc-row ${sev === 'review_recommended' ? 'rc-row-suspicious' : ''}">
          <td class="rc-col-status"><span class="rc-badge ${badgeCls}">${escapeHtml((sim.overall_similarity_pct != null ? sim.overall_similarity_pct : 0) + '%')}</span><div class="rc-ref-sub">${escapeHtml(f.code || '')}</div></td>
          <td><div class="rc-ref-sub"><strong>${escapeHtml(sTxt)}:</strong> ${escapeHtml(f.source_excerpt || '')}<br><strong>${escapeHtml(mTxt)}:</strong> ${escapeHtml(f.matched_excerpt || '')}</div></td>
          <td><div class="rc-ref-text">${escapeHtml(msg)}</div><div class="rc-ref-sub">${metricsLine}</div></td>
        </tr>
      `;
    }).join('');

    const tableHtml = findings.length === 0
      ? `<div class="rc-state-box" style="border:none">${escapeHtml(L.reuseNoFindings || 'No internal text reuse detected.')}</div>`
      : (filtered.length > 0
        ? `<div class="rc-table-wrap"><table class="rc-pkp-table"><thead><tr><th class="rc-col-status">Sim %</th><th style="width:300px">Matched Locations & Excerpts</th><th>Finding & Method Scores</th></tr></thead><tbody>${rowsHtml}</tbody></table></div>`
        : `<div class="rc-state-box" style="border:none">${escapeHtml(L.emptyFilter || 'No matching results.')}</div>`);

    return `
      <div class="rc-alert-box" style="margin-bottom:12px">
        <div>${escapeHtml(disclaimer)}</div>
        ${ver.compared ? `<div class="rc-ref-sub" style="margin-top:4px"><strong>Version Comparison:</strong> ${escapeHtml(ver.version_label || '')} &mdash; ${Number(ver.document_similarity_pct || 0)}% overall similarity</div>` : ''}
      </div>
      <div class="rc-pkp-summary">
        <div class="rc-pkp-summary__item">
          <div class="rc-pkp-summary__label"><span class="rc-dot rc-dot-total"></span>${escapeHtml(L.reuseKpiScore || 'Distinctiveness')}</div>
          <div class="rc-pkp-summary__value">${trSum.internal_originality_score != null ? trSum.internal_originality_score : 100}%</div>
        </div>
        <div class="rc-pkp-summary__item">
          <div class="rc-pkp-summary__label"><span class="rc-dot rc-dot-partial"></span>${escapeHtml(L.reuseKpiMaxSim || 'Max Overlap')}</div>
          <div class="rc-pkp-summary__value">${trSum.max_internal_similarity_pct != null ? trSum.max_internal_similarity_pct : 0}%</div>
        </div>
        <div class="rc-pkp-summary__item">
          <div class="rc-pkp-summary__label"><span class="rc-dot rc-dot-unverified"></span>${escapeHtml(L.reuseKpiTotal || 'Reuse Findings')}</div>
          <div class="rc-pkp-summary__value">${trSum.total_findings_count || 0}</div>
        </div>
        <div class="rc-pkp-summary__item">
          <div class="rc-pkp-summary__label"><span class="rc-dot rc-dot-suspicious"></span>${escapeHtml(L.reuseKpiReview || 'Review')}</div>
          <div class="rc-pkp-summary__value">${trSum.review_recommended_count || 0}</div>
        </div>
      </div>
      <div class="rc-panel">
        <div class="rc-pkp-tabs-bar">
          <div class="rc-pkp-tabs" role="tablist">
            ${rtTab('all', L.reuseFilterAll || 'All', findings.length)}
            ${rtTab('review', L.reuseFilterReview || 'Review', trSum.review_recommended_count || 0)}
            ${rtTab('advisory', L.reuseFilterAdvisory || 'Advisory', trSum.advisory_count || 0)}
            ${ver.compared ? rtTab('version', L.reuseFilterVersion || 'Version', trSum.version_overlap_count || 0) : ''}
          </div>
          <div class="rc-tabs-search">
            <input type="search" class="rc-search" id="rcReuseSearchInput" placeholder="${escapeHtml(L.searchPlaceholder || 'Filter...')}" value="${escapeHtml(state.reuseSearch)}">
          </div>
        </div>
        ${tableHtml}
      </div>
    `;
  }

  function renderAnomalyPanelHtml(report) {
    const anom = report.bibliographic_anomalies || {};
    const anomSum = anom.summary || {};
    const anomInd = anom.statistical_indicators || {};
    const anomDist = anom.distinction_breakdown || {};
    const findings = Array.isArray(anom.findings) ? anom.findings : [];
    const disclaimer = isAr ? (anom.editorial_disclaimer_ar || L.anomDisclaimer || '') : (anom.editorial_disclaimer_en || L.anomDisclaimer || '');

    const q = state.anomalySearch.trim().toLowerCase();
    const filtered = findings.filter((f) => {
      if (state.anomalyFilter === 'review' && f.severity !== 'review_needed') return false;
      if (state.anomalyFilter === 'advisory' && f.severity !== 'advisory') return false;
      if (q) {
        const hay = [f.code, f.category, f.message_en, f.message_ar, f.contextual_explanation_en, f.recommendation_en].join(' ').toLowerCase();
        if (!hay.includes(q)) return false;
      }
      return true;
    });

    const atTab = (key, label, cnt) => `<button type="button" class="rc-pkp-tab ${state.anomalyFilter === key ? 'is-active' : ''}" data-rc-anom-filter="${key}">${escapeHtml(label)} <span class="rc-pkp-tab__count">${cnt}</span></button>`;

    const aSelf = anomDist.author_self_citation || {};
    const jSelf = anomDist.journal_self_citation || {};
    const iConc = anomDist.institutional_concentration || {};
    const oConc = anomDist.overall_concentration || {};

    const rowsHtml = filtered.map((f) => {
      const sev = f.severity || 'advisory';
      const badgeCls = sev === 'review_recommended' || sev === 'review_needed' ? 'rc-badge-suspicious' : 'rc-badge-partial_match';
      const msg = isAr ? (f.message_ar || f.message_en || '') : (f.message_en || '');
      const ctx = isAr ? (f.contextual_explanation_ar || f.contextual_explanation_en || '') : (f.contextual_explanation_en || '');
      const rec = isAr ? (f.recommendation_ar || f.recommendation_en || '') : (f.recommendation_en || '');
      const refsList = Array.isArray(f.affected_reference_indices) && f.affected_reference_indices.length > 0
        ? f.affected_reference_indices.map((i) => `#${i}`).join(', ')
        : '';
      return `
        <tr class="rc-row ${sev === 'review_needed' ? 'rc-row-suspicious' : ''}">
          <td class="rc-col-status"><span class="rc-badge ${badgeCls}">${escapeHtml(sev)}</span><div class="rc-ref-sub">${escapeHtml(f.code || '')}<br>${escapeHtml((f.indicator_value != null ? f.indicator_value : '') + ' ' + (f.unit || ''))}</div></td>
          <td><div class="rc-ref-sub"><strong>${escapeHtml(f.category || '')}</strong>${refsList ? `<br>${escapeHtml(refsList)}` : ''}</div></td>
          <td>
            <div class="rc-ref-text">${escapeHtml(msg)}</div>
            ${ctx ? `<div class="rc-ref-sub">${escapeHtml(ctx)}</div>` : ''}
            ${rec ? `<div class="rc-match-note">${escapeHtml(rec)}</div>` : ''}
          </td>
        </tr>
      `;
    }).join('');

    const tableHtml = findings.length === 0
      ? `<div class="rc-state-box" style="border:none">${escapeHtml(L.anomNoFindings || 'Citation distributions fall within configured thresholds.')}</div>`
      : (filtered.length > 0
        ? `<div class="rc-table-wrap"><table class="rc-pkp-table"><thead><tr><th class="rc-col-status">Severity & Metric</th><th style="width:165px">Category & Refs</th><th>Anomaly, Context & Editorial Recommendation</th></tr></thead><tbody>${rowsHtml}</tbody></table></div>`
        : `<div class="rc-state-box" style="border:none">${escapeHtml(L.emptyFilter || 'No matching results.')}</div>`);

    return `
      <div class="rc-alert-box" style="margin-bottom:12px">
        <div>${escapeHtml(disclaimer)}</div>
        <div class="rc-ref-sub" style="margin-top:6px">
          <strong>${escapeHtml(L.anomDistinctionHeading || 'Concentration Distinction')}:</strong>
          Author Self: ${aSelf.applicable ? `${aSelf.percentage || 0}%` : 'N/A'} &middot;
          Journal Self: ${jSelf.applicable ? `${jSelf.percentage || 0}%` : 'N/A'} &middot;
          Institutional: ${iConc.percentage || 0}% (${escapeHtml(iConc.top_institution || '—')}) &middot;
          Venue HHI: ${oConc.venue_hhi != null ? oConc.venue_hhi : 0} &middot;
          Author HHI: ${oConc.author_hhi != null ? oConc.author_hhi : 0}
        </div>
      </div>
      <div class="rc-pkp-summary">
        <div class="rc-pkp-summary__item">
          <div class="rc-pkp-summary__label"><span class="rc-dot rc-dot-total"></span>${escapeHtml(L.anomKpiScore || 'Distribution Health')}</div>
          <div class="rc-pkp-summary__value">${anomSum.anomaly_health_score != null ? anomSum.anomaly_health_score : 100}%</div>
        </div>
        <div class="rc-pkp-summary__item">
          <div class="rc-pkp-summary__label"><span class="rc-dot rc-dot-suspicious"></span>${escapeHtml(L.anomKpiReview || 'Review Needed')}</div>
          <div class="rc-pkp-summary__value">${anomSum.review_needed_count || 0}</div>
        </div>
        <div class="rc-pkp-summary__item">
          <div class="rc-pkp-summary__label"><span class="rc-dot rc-dot-partial"></span>${escapeHtml(L.anomKpiTotal || 'Anomalies')}</div>
          <div class="rc-pkp-summary__value">${anomSum.total_anomalies_count || 0}</div>
        </div>
        <div class="rc-pkp-summary__item">
          <div class="rc-pkp-summary__label"><span class="rc-dot rc-dot-unverified"></span>${escapeHtml(L.anomKpiHhi || 'Venue HHI')}</div>
          <div class="rc-pkp-summary__value">${anomInd.venue_hhi != null ? anomInd.venue_hhi : 0}</div>
        </div>
      </div>
      <div class="rc-panel">
        <div class="rc-pkp-tabs-bar">
          <div class="rc-pkp-tabs" role="tablist">
            ${atTab('all', L.anomFilterAll || 'All', findings.length)}
            ${atTab('review', L.anomFilterReview || 'Review Needed', anomSum.review_needed_count || 0)}
            ${atTab('advisory', L.anomFilterAdvisory || 'Advisories', anomSum.advisory_count || 0)}
          </div>
          <div class="rc-tabs-search">
            <input type="search" class="rc-search" id="rcAnomSearchInput" placeholder="${escapeHtml(L.searchPlaceholder || 'Filter...')}" value="${escapeHtml(state.anomalySearch)}">
          </div>
        </div>
        ${tableHtml}
      </div>
    `;
  }

  function renderPolicyPanelHtml(report) {
    const ep = report.editorial_policy || {};
    const epMeta = ep.policy_meta || {};
    const epSum = ep.summary || {};
    const rules = Array.isArray(ep.rules_evaluated) ? ep.rules_evaluated : [];
    const fmtVal = (v) => (v == null ? '—' : (typeof v === 'object' ? JSON.stringify(v) : String(v)));

    const q = state.policySearch.trim().toLowerCase();
    const filtered = rules.filter((r) => {
      if (state.policyFilter === 'failed' && r.status !== 'failed') return false;
      if (state.policyFilter === 'blocking' && !(r.status === 'failed' && r.severity === 'blocking')) return false;
      if (state.policyFilter === 'passed' && r.status !== 'passed') return false;
      if (q) {
        const hay = [r.rule_key, r.title_en, r.title_ar, r.message_en, r.message_ar, r.severity].join(' ').toLowerCase();
        if (!hay.includes(q)) return false;
      }
      return true;
    });

    const pTab = (key, label, cnt) => `<button type="button" class="rc-pkp-tab ${state.policyFilter === key ? 'is-active' : ''}" data-rc-policy-filter="${key}">${escapeHtml(label)} <span class="rc-pkp-tab__count">${cnt}</span></button>`;

    const rowsHtml = filtered.map((r) => {
      const st = r.status || 'passed';
      const sev = r.severity || 'recommendation';
      const badgeCls = st === 'failed'
        ? (sev === 'blocking' ? 'rc-badge-suspicious' : 'rc-badge-partial_match')
        : (st === 'disabled' || st === 'not_applicable' ? 'rc-badge-unverified' : 'rc-badge-verified');
      const title = isAr ? (r.title_ar || r.title_en || '') : (r.title_en || '');
      const msg = isAr ? (r.message_ar || r.message_en || '') : (r.message_en || '');
      const act = isAr ? (r.suggested_action_ar || r.suggested_action_en || '') : (r.suggested_action_en || '');
      return `
        <tr class="rc-row ${st === 'failed' && sev === 'blocking' ? 'rc-row-suspicious' : ''}">
          <td class="rc-col-status">
            <span class="rc-badge ${badgeCls}">${escapeHtml(st)}</span>
            <div class="rc-ref-sub">${escapeHtml(sev)}</div>
          </td>
          <td><div class="rc-ref-text"><strong>${escapeHtml(title)}</strong></div><div class="rc-ref-sub">${escapeHtml(r.rule_key || '')}</div></td>
          <td><div class="rc-ref-sub">Actual: <code>${escapeHtml(fmtVal(r.actual_value))}</code><br>Expected: <code>${escapeHtml(fmtVal(r.expected_rule))}</code></div></td>
          <td>
            <div class="rc-ref-text">${escapeHtml(msg)}</div>
            ${act ? `<div class="rc-match-note">${escapeHtml(act)}</div>` : ''}
          </td>
        </tr>
      `;
    }).join('');

    const tableHtml = filtered.length > 0
      ? `<div class="rc-table-wrap"><table class="rc-pkp-table"><thead><tr><th class="rc-col-status">Status & Severity</th><th style="width:190px">Rule</th><th style="width:200px">Actual vs Policy</th><th>Assessment & Editorial Action</th></tr></thead><tbody>${rowsHtml}</tbody></table></div>`
      : `<div class="rc-state-box" style="border:none">${escapeHtml(L.emptyFilter || 'No matching rules.')}</div>`;

    return `
      <div class="rc-alert-box" style="margin-bottom:12px">
        <div>
          <strong>${escapeHtml(epMeta.policy_name || epMeta.template_id || 'Journal Policy')}</strong>
          &middot; ${escapeHtml(L.policyVersionLabel || 'Version')}: <code>v${epMeta.version_number || 1}</code>
          &middot; Template: <code>${escapeHtml(epMeta.template_id || 'standard_peer_review')}</code>
          &middot; Context: <code>#${epMeta.context_id || 0}</code>
          ${epMeta.policy_hash ? `&middot; Hash: <code>${escapeHtml(String(epMeta.policy_hash).slice(0, 10))}</code>` : ''}
        </div>
      </div>
      <div class="rc-pkp-summary">
        <div class="rc-pkp-summary__item">
          <div class="rc-pkp-summary__label"><span class="rc-dot rc-dot-total"></span>${escapeHtml(L.policyKpiScore || 'Policy Compliance')}</div>
          <div class="rc-pkp-summary__value">${epSum.compliance_score != null ? epSum.compliance_score : 100}%</div>
        </div>
        <div class="rc-pkp-summary__item">
          <div class="rc-pkp-summary__label"><span class="rc-dot rc-dot-suspicious"></span>${escapeHtml(L.policyKpiBlocking || 'Blocking')}</div>
          <div class="rc-pkp-summary__value">${epSum.blocking_count || 0}</div>
        </div>
        <div class="rc-pkp-summary__item">
          <div class="rc-pkp-summary__label"><span class="rc-dot rc-dot-partial"></span>${escapeHtml(L.policyKpiWarnings || 'Warnings')}</div>
          <div class="rc-pkp-summary__value">${epSum.warnings_count || 0}</div>
        </div>
        <div class="rc-pkp-summary__item">
          <div class="rc-pkp-summary__label"><span class="rc-dot rc-dot-unverified"></span>${escapeHtml(L.policyKpiRecs || 'Recommendations')}</div>
          <div class="rc-pkp-summary__value">${epSum.recommendations_count || 0}</div>
        </div>
      </div>
      <div class="rc-panel">
        <div class="rc-pkp-tabs-bar">
          <div class="rc-pkp-tabs" role="tablist">
            ${pTab('all', L.policyFilterAll || 'All Rules', rules.length)}
            ${pTab('failed', L.policyFilterFailed || 'Non-Compliant', epSum.failed_count || 0)}
            ${pTab('blocking', L.policyFilterBlocking || 'Blocking Only', epSum.blocking_count || 0)}
            ${pTab('passed', L.policyFilterPassed || 'Passed', epSum.passed_count || 0)}
          </div>
          <div class="rc-tabs-search">
            <input type="search" class="rc-search" id="rcPolicySearchInput" placeholder="${escapeHtml(L.searchPlaceholder || 'Filter...')}" value="${escapeHtml(state.policySearch)}">
          </div>
        </div>
        ${tableHtml}
      </div>
    `;
  }

  function renderRevisionPanelHtml(report) {
    const rev = report.revision_comparison || {};
    const sum = rev.summary || {};
    const versions = rev.versions || {};
    const baseV = versions.base || {};
    const revV = versions.revised || {};
    const verdict = isAr ? (rev.verdict_ar || rev.verdict_en || '') : (rev.verdict_en || '');
    const refsDiff = rev.references_diff || {};
    const citsDiff = rev.citations_diff || {};
    const secDiff = rev.sections_diff || {};
    const elDiff = rev.elements_diff || {};
    const declDiff = rev.declarations_diff || {};
    const issDiff = rev.issues_diff || {};

    const rTab = (key, label, cnt) => `<button type="button" class="rc-pkp-tab ${state.revisionTab === key ? 'is-active' : ''}" data-rc-rev-tab="${key}">${escapeHtml(label)} <span class="rc-pkp-tab__count">${cnt}</span></button>`;

    let bodyHtml = '';
    if (state.revisionTab === 'references') {
      const rows = []
        .concat((refsDiff.added || []).map((r) => `<tr class="rc-row"><td><span class="rc-badge rc-badge-verified">added</span></td><td>#${r.revised_index || ''}</td><td>${escapeHtml(r.raw_text || '')}</td></tr>`))
        .concat((refsDiff.removed || []).map((r) => `<tr class="rc-row rc-row-suspicious"><td><span class="rc-badge rc-badge-suspicious">removed</span></td><td>#${r.base_index || ''}</td><td>${escapeHtml(r.raw_text || '')}</td></tr>`))
        .concat((refsDiff.modified || []).map((r) => `<tr class="rc-row"><td><span class="rc-badge rc-badge-partial_match">modified (${r.similarity_pct || 0}%)</span></td><td>#${r.base_index || ''} &rarr; #${r.revised_index || ''}</td><td><div><strong>Before:</strong> ${escapeHtml(r.before_text || '')}</div><div class="rc-match-note"><strong>After:</strong> ${escapeHtml(r.after_text || '')}</div></td></tr>`));
      bodyHtml = rows.length > 0
        ? `<div class="rc-table-wrap"><table class="rc-pkp-table"><thead><tr><th class="rc-col-status">Change</th><th style="width:110px">Index</th><th>Bibliographic Entry</th></tr></thead><tbody>${rows.join('')}</tbody></table></div>`
        : `<div class="rc-state-box" style="border:none">${escapeHtml(L.revNoChanges || 'No reference changes detected.')}</div>`;
    } else if (state.revisionTab === 'citations') {
      const rows = []
        .concat((citsDiff.added || []).map((c) => `<tr class="rc-row"><td><span class="rc-badge rc-badge-verified">citation added</span></td><td>${escapeHtml(c.citation || '')}</td><td>${escapeHtml(c.sentence || '')}</td></tr>`))
        .concat((citsDiff.removed || []).map((c) => `<tr class="rc-row rc-row-suspicious"><td><span class="rc-badge rc-badge-suspicious">citation removed</span></td><td>${escapeHtml(c.citation || '')}</td><td>${escapeHtml(c.sentence || '')}</td></tr>`))
        .concat((citsDiff.orphans_resolved || []).map((o) => `<tr class="rc-row"><td><span class="rc-badge rc-badge-verified">orphan resolved</span></td><td>${escapeHtml(o.citation || '')}</td><td>${escapeHtml(o.snippet || '')}</td></tr>`))
        .concat((citsDiff.orphans_introduced || []).map((o) => `<tr class="rc-row rc-row-suspicious"><td><span class="rc-badge rc-badge-suspicious">orphan new</span></td><td>${escapeHtml(o.citation || '')}</td><td>${escapeHtml(o.snippet || '')}</td></tr>`));
      bodyHtml = rows.length > 0
        ? `<div class="rc-table-wrap"><table class="rc-pkp-table"><thead><tr><th class="rc-col-status">Change</th><th style="width:130px">Citation</th><th>Sentence / Context</th></tr></thead><tbody>${rows.join('')}</tbody></table></div>`
        : `<div class="rc-state-box" style="border:none">${escapeHtml(L.revNoChanges || 'No citation changes detected.')}</div>`;
    } else if (state.revisionTab === 'structure') {
      const rows = []
        .concat((secDiff.added || []).map((x) => `<tr class="rc-row"><td><span class="rc-badge rc-badge-verified">section added</span></td><td>${escapeHtml(x.heading || x.canonical_type || '')}</td><td>${x.word_count || 0} words</td></tr>`))
        .concat((secDiff.removed || []).map((x) => `<tr class="rc-row rc-row-suspicious"><td><span class="rc-badge rc-badge-suspicious">section removed</span></td><td>${escapeHtml(x.heading || x.canonical_type || '')}</td><td>${x.word_count || 0} words</td></tr>`))
        .concat((secDiff.modified || []).map((x) => `<tr class="rc-row"><td><span class="rc-badge rc-badge-partial_match">section modified</span></td><td>${escapeHtml(x.after_heading || '')}</td><td>${x.before_words || 0} &rarr; ${x.after_words || 0} words (&Delta; ${x.word_delta || 0})</td></tr>`))
        .concat((elDiff.added || []).map((e) => `<tr class="rc-row"><td><span class="rc-badge rc-badge-verified">element added</span></td><td>${escapeHtml(`${e.type || ''} #${e.display_number || ''}`)}</td><td>${escapeHtml(e.caption || '')}</td></tr>`))
        .concat((elDiff.removed || []).map((e) => `<tr class="rc-row rc-row-suspicious"><td><span class="rc-badge rc-badge-suspicious">element removed</span></td><td>${escapeHtml(`${e.type || ''} #${e.display_number || ''}`)}</td><td>${escapeHtml(e.caption || '')}</td></tr>`))
        .concat((elDiff.modified || []).map((e) => `<tr class="rc-row"><td><span class="rc-badge rc-badge-partial_match">element modified</span></td><td>${escapeHtml(`${e.type || ''} #${e.display_number || ''}`)}</td><td>${escapeHtml(e.before_caption || '')} &rarr; ${escapeHtml(e.after_caption || '')}</td></tr>`))
        .concat((declDiff.changed || []).map((d) => `<tr class="rc-row"><td><span class="rc-badge rc-badge-partial_match">declaration</span></td><td>${escapeHtml(d.declaration || '')}</td><td>${escapeHtml(d.before_status || '')} &rarr; ${escapeHtml(d.after_status || '')}</td></tr>`));
      bodyHtml = rows.length > 0
        ? `<div class="rc-table-wrap"><table class="rc-pkp-table"><thead><tr><th class="rc-col-status">Kind</th><th style="width:180px">Target</th><th>Before &rarr; After Details</th></tr></thead><tbody>${rows.join('')}</tbody></table></div>`
        : `<div class="rc-state-box" style="border:none">${escapeHtml(L.revNoChanges || 'No section, table/figure, or declaration changes detected.')}</div>`;
    } else {
      const rows = []
        .concat((issDiff.resolved_issues || []).map((iss) => `<tr class="rc-row"><td><span class="rc-badge rc-badge-verified">resolved</span></td><td>${escapeHtml(iss.module_id || '')}<div class="rc-ref-sub">${escapeHtml(iss.code || '')}</div></td><td>${escapeHtml(isAr ? (iss.message_ar || iss.message_en || '') : (iss.message_en || ''))}</td></tr>`))
        .concat((issDiff.new_issues || []).map((iss) => `<tr class="rc-row rc-row-suspicious"><td><span class="rc-badge rc-badge-suspicious">new (${escapeHtml(iss.severity || '')})</span></td><td>${escapeHtml(iss.module_id || '')}<div class="rc-ref-sub">${escapeHtml(iss.code || '')}</div></td><td>${escapeHtml(isAr ? (iss.message_ar || iss.message_en || '') : (iss.message_en || ''))}</td></tr>`))
        .concat((issDiff.persisting_issues || []).map((iss) => `<tr class="rc-row"><td><span class="rc-badge rc-badge-partial_match">persisting</span></td><td>${escapeHtml(iss.module_id || '')}<div class="rc-ref-sub">${escapeHtml(iss.code || '')}</div></td><td>${escapeHtml(isAr ? (iss.message_ar || iss.message_en || '') : (iss.message_en || ''))}</td></tr>`));
      bodyHtml = rows.length > 0
        ? `<div class="rc-table-wrap"><table class="rc-pkp-table"><thead><tr><th class="rc-col-status">Resolution Status</th><th style="width:190px">Module & Code</th><th>Issue Summary</th></tr></thead><tbody>${rows.join('')}</tbody></table></div>`
        : `<div class="rc-state-box" style="border:none">${escapeHtml(L.revNoChanges || 'No resolved or new issues tracked.')}</div>`;
    }

    return `
      <div class="rc-alert-box" style="margin-bottom:12px">
        <div><strong>${escapeHtml(verdict)}</strong></div>
        <div class="rc-ref-sub" style="margin-top:6px">
          <strong>Base:</strong> ${escapeHtml(baseV.file_name || '')} (File #${baseV.submission_file_id || '—'} &middot; <code>${escapeHtml(String(baseV.file_checksum || '').slice(0, 12) || '—')}</code>)
          &nbsp;&rarr;&nbsp;
          <strong>Revised:</strong> ${escapeHtml(revV.file_name || '')} (File #${revV.submission_file_id || '—'} &middot; <code>${escapeHtml(String(revV.file_checksum || '').slice(0, 12) || '—')}</code>)
        </div>
      </div>
      <div class="rc-pkp-summary">
        <div class="rc-pkp-summary__item">
          <div class="rc-pkp-summary__label"><span class="rc-dot rc-dot-verified"></span>${escapeHtml(L.revResolvedIssues || 'Resolved')}</div>
          <div class="rc-pkp-summary__value">${sum.resolved_issues_count || 0}</div>
        </div>
        <div class="rc-pkp-summary__item">
          <div class="rc-pkp-summary__label"><span class="rc-dot rc-dot-suspicious"></span>${escapeHtml(L.revNewIssues || 'New Issues')}</div>
          <div class="rc-pkp-summary__value">${sum.new_issues_count || 0}</div>
        </div>
        <div class="rc-pkp-summary__item">
          <div class="rc-pkp-summary__label"><span class="rc-dot rc-dot-total"></span>${escapeHtml(L.revRefsAdded || 'Refs Added / Removed')}</div>
          <div class="rc-pkp-summary__value">+${sum.references_added_count || 0} / -${sum.references_removed_count || 0}</div>
        </div>
        <div class="rc-pkp-summary__item">
          <div class="rc-pkp-summary__label"><span class="rc-dot rc-dot-partial"></span>${escapeHtml(L.revRefsModified || 'Modified Refs')}</div>
          <div class="rc-pkp-summary__value">${sum.references_modified_count || 0}</div>
        </div>
      </div>
      <div class="rc-panel">
        <div class="rc-pkp-tabs-bar">
          <div class="rc-pkp-tabs" role="tablist">
            ${rTab('issues', `${L.revResolvedIssues || 'Resolved'} / ${L.revNewIssues || 'New'}`, (sum.resolved_issues_count || 0) + (sum.new_issues_count || 0))}
            ${rTab('references', 'References Diff', (sum.references_added_count || 0) + (sum.references_removed_count || 0) + (sum.references_modified_count || 0))}
            ${rTab('citations', 'Citations Diff', (sum.citations_added_count || 0) + (sum.citations_removed_count || 0))}
            ${rTab('structure', 'Sections, Elements & Declarations', (sum.sections_changed_count || 0) + (sum.elements_changed_count || 0) + (sum.declarations_changed_count || 0))}
          </div>
        </div>
        ${bodyHtml}
      </div>
    `;
  }

  function computeLocalOverview(report) {
    if (report && report.dashboard_overview && Array.isArray(report.dashboard_overview.categories)) {
      return report.dashboard_overview;
    }
    const s = (report && report.summary) || {};
    const cats = [{
      key: 'references',
      tab: 'references',
      title_en: 'References & Citations',
      title_ar: 'المصادر والاستشهادات',
      score: Math.max(0, Math.min(100, s.integrity_score || 0)),
      issues_count: (s.suspicious_count || 0) + (s.unverified_count || 0) + (s.uncited_count || 0) + (s.orphan_citations_count || 0),
    }];
    if (report.manuscript_structure && report.manuscript_structure.enabled) {
      cats.push({ key: 'manuscript_structure', tab: 'structure', title_en: 'Manuscript Structure', title_ar: 'بنية المخطوطة', score: s.structure_completeness_score ?? 100, issues_count: s.structure_issues_count || 0 });
    }
    if (report.statistical_audit && report.statistical_audit.enabled) {
      cats.push({ key: 'statistical_audit', tab: 'integrity', title_en: 'Statistical Reporting', title_ar: 'التقارير الإحصائية', score: s.stat_integrity_score ?? 100, issues_count: (s.stat_deficiencies_count || 0) + (s.stat_recommendations_count || 0) });
    }
    if (report.ethics_compliance && report.ethics_compliance.enabled) {
      cats.push({ key: 'ethics_compliance', tab: 'integrity', title_en: 'Ethics & Declarations', title_ar: 'الأخلاقيات والإفصاحات', score: s.ethics_compliance_score ?? 100, issues_count: (s.ethics_verification_required_count || 0) + (s.ethics_advisory_count || 0) });
    }
    if (report.editorial_policy && report.editorial_policy.enabled) {
      cats.push({ key: 'editorial_policy', tab: 'revisions', title_en: 'Journal Policy', title_ar: 'سياسة المجلة', score: s.policy_compliance_score ?? 100, issues_count: (report.editorial_policy.summary && report.editorial_policy.summary.failed_count) || 0 });
    }
    const avg = cats.length > 0 ? Math.round(cats.reduce((acc, c) => acc + (c.score || 0), 0) / cats.length) : 0;
    const sev = { blocking: 0, warning: 0, advisory: 0, info: 0 };
    const std = (report && report.modules && Array.isArray(report.modules.standardized_findings)) ? report.modules.standardized_findings : [];
    std.forEach((f) => { if (sev[f.severity] != null) sev[f.severity]++; });
    return { overall_score: avg, categories: cats, severity_counts: sev, editorial_recommendations: [] };
  }

  function renderOverviewPanelHtml(report) {
    const ov = computeLocalOverview(report);
    const cats = Array.isArray(ov.categories) ? ov.categories : [];
    const sev = ov.severity_counts || { blocking: 0, warning: 0, advisory: 0, info: 0 };
    const recs = Array.isArray(ov.editorial_recommendations) ? ov.editorial_recommendations : [];

    const catRows = cats.map((c) => {
      const sc = Math.max(0, Math.min(100, c.score || 0));
      const barCls = sc >= 82 ? 'rc-cat-bar--ok' : (sc >= 60 ? 'rc-cat-bar--warn' : 'rc-cat-bar--danger');
      const title = isAr ? (c.title_ar || c.title_en || c.key) : (c.title_en || c.key);
      return `
        <div class="rc-cat-row">
          <div>
            <button type="button" class="rc-pkp-btn--link" data-rc-view="${escapeHtml(c.tab || 'overview')}">${escapeHtml(title)}</button>
            <span class="rc-ref-sub">(${c.issues_count || 0} ${escapeHtml(isAr ? 'ملاحظات' : 'items')})</span>
          </div>
          <div class="rc-cat-bar ${barCls}" aria-hidden="true"><span style="width:${sc}%"></span></div>
          <div style="text-align:end;font-weight:700;color:var(--rc-navy)">${sc}%</div>
        </div>
      `;
    }).join('');

    const recList = recs.length > 0
      ? `<ul class="rc-rec-list">${recs.map((r) => {
          const pri = r.priority || 'info';
          const badgeCls = pri === 'blocking' ? 'rc-badge-suspicious' : (pri === 'warning' ? 'rc-badge-partial_match' : 'rc-badge-verified');
          const txt = isAr ? (r.ar || r.en || '') : (r.en || '');
          return `<li><div><span class="rc-badge ${badgeCls}">${escapeHtml(pri)}</span> <span>${escapeHtml(txt)}</span></div>${r.tab && r.tab !== 'overview' ? `<button type="button" class="rc-pkp-btn--link" data-rc-view="${escapeHtml(r.tab)}">${escapeHtml(isAr ? 'فحص' : 'Inspect')} &rarr;</button>` : ''}</li>`;
        }).join('')}</ul>`
      : `<div class="rc-ref-sub">${escapeHtml(L.policyNoViolations || 'All active checks completed.')}</div>`;

    return `
      <div class="rc-sev-strip" aria-label="${escapeHtml(L.severityHeading || 'Severity Breakdown')}">
        <span class="rc-sev-pill rc-sev-pill--blocking">${escapeHtml(isAr ? 'ملزمة (Blocking)' : 'Blocking')}: ${sev.blocking || 0}</span>
        <span class="rc-sev-pill rc-sev-pill--warning">${escapeHtml(isAr ? 'تحذيرات' : 'Warnings')}: ${sev.warning || 0}</span>
        <span class="rc-sev-pill rc-sev-pill--advisory">${escapeHtml(isAr ? 'إرشادية' : 'Advisories')}: ${sev.advisory || 0}</span>
        <span class="rc-sev-pill">${escapeHtml(isAr ? 'متوسط التقييم العام' : 'Overall Mean Integrity')}: ${ov.overall_score != null ? ov.overall_score : 0}%</span>
      </div>
      <div class="rc-dash-grid">
        <section class="rc-card">
          <div class="rc-card__head"><span>${escapeHtml(L.categoryScoresHeading || 'Independent Category Scores')}</span><span>${cats.length}</span></div>
          <div class="rc-card__body">${catRows}</div>
        </section>
        <section class="rc-card">
          <div class="rc-card__head"><span>${escapeHtml(L.recommendationsHeading || 'Editorial Recommendations')}</span><button type="button" class="rc-pkp-btn--link" data-rc-view="evidence">${escapeHtml(L.tabEvidence || 'Evidence Explorer')}</button></div>
          <div class="rc-card__body">${recList}</div>
        </section>
      </div>
    `;
  }

  function renderEvidenceExplorerPanelHtml(report) {
    const std = (report.modules && Array.isArray(report.modules.standardized_findings)) ? report.modules.standardized_findings : [];
    const mods = Array.from(new Set(std.map((f) => String(f.module_id || 'module'))));
    const q = state.evidenceSearch.trim().toLowerCase();

    const filtered = std.filter((f) => {
      if (state.evidenceSeverity !== 'all' && f.severity !== state.evidenceSeverity) return false;
      if (state.evidenceModule !== 'all' && f.module_id !== state.evidenceModule) return false;
      if (q) {
        const hay = [f.module_id, f.code, f.message_en, f.message_ar, f.suggested_action_en, JSON.stringify(f.location || {}), JSON.stringify(f.evidence || {})].join(' ').toLowerCase();
        if (!hay.includes(q)) return false;
      }
      return true;
    });

    const sevTab = (key, label, cnt) => `<button type="button" class="rc-pkp-tab ${state.evidenceSeverity === key ? 'is-active' : ''}" data-rc-ev-sev="${key}">${escapeHtml(label)} <span class="rc-pkp-tab__count">${cnt}</span></button>`;
    const cBlock = std.filter((f) => f.severity === 'blocking').length;
    const cWarn = std.filter((f) => f.severity === 'warning').length;
    const cAdv = std.filter((f) => f.severity === 'advisory').length;

    const modOpts = `<option value="all">${escapeHtml(isAr ? 'جميع المدققات' : 'All Modules')}</option>` +
      mods.map((m) => `<option value="${escapeHtml(m)}" ${state.evidenceModule === m ? 'selected' : ''}>${escapeHtml(m)}</option>`).join('');

    const rowsHtml = filtered.map((f, idx) => {
      const fKey = `${f.module_id || ''}:${f.code || ''}:${idx}`;
      const isResolved = Boolean(state.resolvedFindings[fKey]);
      const sev = f.severity || 'advisory';
      const badgeCls = sev === 'blocking' ? 'rc-badge-suspicious' : (sev === 'warning' ? 'rc-badge-partial_match' : 'rc-badge-verified');
      const msg = isAr ? (f.message_ar || f.message_en || '') : (f.message_en || '');
      const act = isAr ? (f.suggested_action_ar || f.suggested_action_en || '') : (f.suggested_action_en || '');
      const locStr = f.location && Object.keys(f.location).length > 0 ? JSON.stringify(f.location) : 'manuscript';
      const evStr = f.evidence && Object.keys(f.evidence).length > 0 ? JSON.stringify(f.evidence).slice(0, 180) : '';
      const confPct = Math.round((f.confidence || 0.75) * 100);
      return `
        <tr class="rc-row ${isResolved ? 'rc-row-resolved' : (sev === 'blocking' ? 'rc-row-suspicious' : '')}">
          <td class="rc-col-status">
            <span class="rc-badge ${badgeCls}">${escapeHtml(sev)}</span>
            <div class="rc-ref-sub">${confPct}% (${escapeHtml(f.confidence_tier || 'medium')})</div>
            <label class="rc-ref-sub" style="display:block;margin-top:4px;cursor:pointer">
              <input type="checkbox" data-rc-ev-resolve="${escapeHtml(fKey)}" ${isResolved ? 'checked' : ''}> ${escapeHtml(L.markResolved || 'Reviewed')}
            </label>
          </td>
          <td class="rc-ref-sub"><strong>${escapeHtml(f.module_id || '')}</strong><br>${escapeHtml(f.code || '')}<br><code>${escapeHtml(locStr)}</code></td>
          <td>
            <div class="rc-ref-text">${escapeHtml(msg)}</div>
            ${evStr ? `<div class="rc-ref-sub"><code>${escapeHtml(evStr)}</code></div>` : ''}
            ${act ? `<div class="rc-match-note">${escapeHtml(act)}</div>` : ''}
          </td>
        </tr>
      `;
    }).join('');

    const tableHtml = filtered.length > 0
      ? `<div class="rc-table-wrap"><table class="rc-pkp-table"><thead><tr><th class="rc-col-status">${escapeHtml(isAr ? 'الخطورة والمراجعة' : 'Severity & Review')}</th><th style="width:210px">${escapeHtml(isAr ? 'المصدر والموضع' : 'Module & Location')}</th><th>${escapeHtml(isAr ? 'النتيجة والدليل والإجراء' : 'Finding, Evidence & Action')}</th></tr></thead><tbody>${rowsHtml}</tbody></table></div>`
      : `<div class="rc-state-box" style="border:none">${escapeHtml(L.emptyFilter || 'No matching findings.')}</div>`;

    return `
      <div class="rc-panel">
        <div class="rc-pkp-tabs-bar">
          <div class="rc-pkp-tabs" role="tablist">
            ${sevTab('all', L.filterAll || 'All', std.length)}
            ${sevTab('blocking', 'Blocking', cBlock)}
            ${sevTab('warning', 'Warning', cWarn)}
            ${sevTab('advisory', 'Advisory', cAdv)}
          </div>
          <div class="rc-tabs-search" style="display:flex;gap:8px;flex-wrap:wrap">
            <select id="rcEvModuleSelect" class="rc-select">${modOpts}</select>
            <input type="search" class="rc-search" id="rcEvSearchInput" placeholder="${escapeHtml(L.searchPlaceholder || 'Filter evidence...')}" value="${escapeHtml(state.evidenceSearch)}">
          </div>
        </div>
        ${tableHtml}
      </div>
    `;
  }

  function renderAuditHistoryHtml() {
    const revs = Array.isArray(state.revisions) ? state.revisions : [];
    if (revs.length === 0) {
      return '';
    }
    const rows = revs.map((rv) => `
      <tr class="rc-row">
        <td><strong>v${rv.revision_number || 1}</strong> (#${rv.report_id || ''})</td>
        <td>${escapeHtml(rv.file_name || '')} <span class="rc-ref-sub">File #${rv.submission_file_id || ''}</span></td>
        <td><code>${escapeHtml(String(rv.file_checksum || '').slice(0, 12) || '—')}</code></td>
        <td>${rv.summary && rv.summary.integrity_score != null ? `${rv.summary.integrity_score}%` : '—'}</td>
        <td class="rc-ref-sub">${escapeHtml(rv.created_at || '')}</td>
      </tr>
    `).join('');
    return `
      <section class="rc-card" style="margin-bottom:14px">
        <div class="rc-card__head"><span>${escapeHtml(L.auditHistoryHeading || 'Audit History & Linked OJS Files')}</span><span>${revs.length}</span></div>
        <div class="rc-table-wrap"><table class="rc-pkp-table"><thead><tr><th>Revision</th><th>Submission File</th><th>SHA-256 Hash</th><th>Score</th><th>Timestamp</th></tr></thead><tbody>${rows}</tbody></table></div>
      </section>
    `;
  }

  function renderAnalyticsPanelHtml() {
    const a = state.journalAnalytics;
    if (!a) {
      return `<div class="rc-state-box"><div class="rc-spinner"></div></div>`;
    }
    if (!a.has_data) {
      return `<div class="rc-state-box">${escapeHtml(L.analyticsEmpty || 'No persisted audit reports exist for this journal yet.')}</div>`;
    }
    const avg = a.average_scores || {};
    const dist = a.recommendation_distribution || {};
    const agg = a.aggregates || {};
    const bStats = a.batch_queue_stats || {};
    const recent = Array.isArray(a.recent_audits) ? a.recent_audits : [];

    const fmtAvg = (val) => (val != null ? `${val}%` : '—');
    const recentRows = recent.map((r) => `
      <tr class="rc-row">
        <td>#${r.submission_id || ''}</td>
        <td>${escapeHtml(r.file_name || '')}<div class="rc-ref-sub"><code>${escapeHtml(String(r.file_checksum || '').slice(0, 12) || '—')}</code></div></td>
        <td>${r.integrity_score != null ? `${r.integrity_score}%` : '—'}</td>
        <td>${r.policy_compliance_score != null ? `${r.policy_compliance_score}%` : '—'}</td>
        <td><span class="rc-badge ${r.recommendation_level === 'high_risk' ? 'rc-badge-suspicious' : (r.recommendation_level === 'ready' ? 'rc-badge-verified' : 'rc-badge-partial_match')}">${escapeHtml(r.recommendation_level || '')}</span></td>
        <td class="rc-ref-sub">${escapeHtml(r.created_at || '')}</td>
      </tr>
    `).join('');

    return `
      <div class="rc-dash-grid">
        <section class="rc-card">
          <div class="rc-card__head"><span>${escapeHtml(isAr ? 'متوسطات الجودة للمجلة (من التقارير الفعلية)' : 'Journal Quality Averages (Derived from Real Audits)')}</span><span>#${a.context_id || ''}</span></div>
          <div class="rc-card__body">
            <div class="rc-cat-row"><span>Audited Submissions / Reports</span><span></span><strong>${a.unique_submissions || 0} / ${a.total_reports || 0}</strong></div>
            <div class="rc-cat-row"><span>Mean Reference Integrity</span><span></span><strong>${fmtAvg(avg.integrity_score)}</strong></div>
            <div class="rc-cat-row"><span>Mean Policy Compliance</span><span></span><strong>${fmtAvg(avg.policy_compliance_score)}</strong></div>
            <div class="rc-cat-row"><span>Mean Ethics Compliance</span><span></span><strong>${fmtAvg(avg.ethics_compliance_score)}</strong></div>
            <div class="rc-cat-row"><span>Mean Structure Completeness</span><span></span><strong>${fmtAvg(avg.structure_completeness_score)}</strong></div>
            <div class="rc-cat-row"><span>Mean Statistical Integrity</span><span></span><strong>${fmtAvg(avg.stat_integrity_score)}</strong></div>
          </div>
        </section>
        <section class="rc-card">
          <div class="rc-card__head"><span>${escapeHtml(isAr ? 'التوزيع التحريري وإجماليات التدقيق' : 'Recommendation Distribution & Totals')}</span><span>Queue: ${bStats.completed_items || 0} done</span></div>
          <div class="rc-card__body">
            <div class="rc-cat-row"><span>Ready / Review Needed / High Risk</span><span></span><strong>${dist.ready || 0} / ${dist.review_needed || 0} / ${dist.high_risk || 0}</strong></div>
            <div class="rc-cat-row"><span>Total References Audited</span><span></span><strong>${agg.total_references_audited || 0}</strong></div>
            <div class="rc-cat-row"><span>Verified / Suspicious / Retracted</span><span></span><strong>${agg.verified_references_total || 0} / ${agg.suspicious_references_total || 0} / ${agg.retracted_references_total || 0}</strong></div>
            <div class="rc-cat-row"><span>Official DOIs Discovered</span><span></span><strong>${agg.missing_doi_found_total || 0}</strong></div>
            <div class="rc-cat-row"><span>Policy Blocking Triggers</span><span></span><strong>${agg.policy_blocking_total || 0}</strong></div>
          </div>
        </section>
      </div>
      <section class="rc-card">
        <div class="rc-card__head"><span>${escapeHtml(isAr ? 'أحدث تقارير تدقيق المجلة' : 'Recent Journal Audit History')}</span><span>${recent.length}</span></div>
        <div class="rc-table-wrap"><table class="rc-pkp-table"><thead><tr><th>Sub ID</th><th>File & Hash</th><th>Integrity</th><th>Policy</th><th>Recommendation</th><th>Timestamp</th></tr></thead><tbody>${recentRows}</tbody></table></div>
      </section>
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
    const hasContext = Boolean(report.citation_context && report.citation_context.summary);
    const ccSum = hasContext ? (report.citation_context.summary || {}) : {};
    const ccIssues = (ccSum.potentially_unrelated_count || 0) + (ccSum.unsupported_claims_count || 0) + (ccSum.concentration_alerts_count || 0);
    const hasStat = Boolean(report.statistical_audit && report.statistical_audit.enabled);
    const statSum = hasStat ? (report.statistical_audit.summary || {}) : {};
    const statIssues = (statSum.deficiencies_count || 0) + (statSum.recommendations_count || 0);
    const hasEthics = Boolean(report.ethics_compliance && report.ethics_compliance.enabled);
    const ethicsSum = hasEthics ? (report.ethics_compliance.summary || {}) : {};
    const ethicsIssues = (ethicsSum.verification_required_count || 0) + (ethicsSum.advisory_count || 0);
    const hasImages = Boolean(report.image_integrity && report.image_integrity.enabled);
    const imgSum = hasImages ? (report.image_integrity.summary || {}) : {};
    const imgAlertCnt = (imgSum.exact_duplicates_count || 0) + (imgSum.potential_duplicates_count || 0);
    const imgAllCnt = imgSum.total_findings_count || 0;
    const hasAbstract = Boolean(report.abstract_consistency && report.abstract_consistency.enabled);
    const absSum = hasAbstract ? (report.abstract_consistency.summary || {}) : {};
    const absIssues = absSum.total_findings_count || 0;
    const absMajor = (absSum.major_discrepancies_count || 0) + (absSum.verification_needed_count || 0);
    const hasStructure = Boolean(report.manuscript_structure && report.manuscript_structure.enabled);
    const strSum = hasStructure ? (report.manuscript_structure.summary || {}) : {};
    const strIssues = strSum.issues_count || 0;
    const strDefs = strSum.deficiencies_count || 0;
    const hasRev = Boolean(report.revision_comparison && report.revision_comparison.enabled);
    const revSum = hasRev ? (report.revision_comparison.summary || {}) : {};
    const revChanges = (revSum.references_added_count || 0) + (revSum.references_removed_count || 0) + (revSum.resolved_issues_count || 0) + (revSum.new_issues_count || 0);
    const hasReuse = Boolean(report.text_reuse && report.text_reuse.enabled);
    const reuseSum = hasReuse ? (report.text_reuse.summary || {}) : {};
    const reuseCnt = reuseSum.total_findings_count || 0;
    const reuseRev = reuseSum.review_recommended_count || 0;
    const hasAnom = Boolean(report.bibliographic_anomalies && report.bibliographic_anomalies.enabled);
    const anomSum = hasAnom ? (report.bibliographic_anomalies.summary || {}) : {};
    const anomCnt = anomSum.total_anomalies_count || 0;
    const anomRev = anomSum.review_needed_count || 0;
    const hasPolicy = Boolean(report.editorial_policy && report.editorial_policy.enabled);
    const polSum = hasPolicy ? (report.editorial_policy.summary || {}) : {};
    const polFailed = polSum.failed_count || 0;
    const polWarn = (polSum.blocking_count || 0) + (polSum.warnings_count || 0);

    if (!crEnabled && state.activeView === 'elements') {
      state.activeView = 'references';
    }
    if (!hasForensics && state.activeView === 'forensics') {
      state.activeView = 'references';
    }
    if (!hasContext && state.activeView === 'context') {
      state.activeView = 'references';
    }
    if (!hasStat && state.activeView === 'statistics') {
      state.activeView = 'references';
    }
    if (!hasEthics && state.activeView === 'ethics') {
      state.activeView = 'references';
    }
    if (!hasImages && state.activeView === 'images') {
      state.activeView = 'references';
    }
    if (!hasAbstract && state.activeView === 'abstract') {
      state.activeView = 'references';
    }
    if (!hasStructure && state.activeView === 'structure') {
      state.activeView = 'references';
    }
    if (!hasReuse && state.activeView === 'reuse') {
      state.activeView = 'references';
    }
    if (!hasPolicy && state.activeView === 'policy') {
      state.activeView = 'references';
    }
    if (!hasAnom && state.activeView === 'anomalies') {
      state.activeView = 'references';
    }
    if (!hasRev && state.activeView === 'revisions') {
      state.activeView = 'references';
    }

    const recLevel = s.recommendation_level || 'review_needed';
    const recText = recLevel === 'ready' ? (L.recReady || '') : (recLevel === 'high_risk' ? (L.recHighRisk || '') : (L.recReview || ''));
    const stdFindings = (report.modules && Array.isArray(report.modules.standardized_findings)) ? report.modules.standardized_findings : [];
    const blockWarnCount = stdFindings.filter((f) => f.severity === 'blocking' || f.severity === 'warning').length;

    const citationsIssueCount = ccIssues + anomCnt + forensicsAlertsCnt;
    const structureIssueCount = strIssues + absIssues + crIssues;
    const integrityIssueCount = statIssues + ethicsIssues + imgAllCnt + reuseCnt;
    const revisionsIssueCount = polFailed + revChanges;

    const mainTab = (key, label, count, warnCount) => `
      <button type="button"
              role="tab"
              aria-selected="${state.activeView === key ? 'true' : 'false'}"
              tabindex="${state.activeView === key ? '0' : '-1'}"
              class="rc-view-btn ${state.activeView === key ? 'is-active' : ''}"
              data-rc-view="${key}">
        <span>${escapeHtml(label)}</span>
        ${count != null ? `<span class="rc-view-btn__count">${count}</span>` : ''}
        ${warnCount > 0 ? `<span class="rc-view-btn__warn">${warnCount}</span>` : ''}
      </button>
    `;

    const viewSwitcherHtml = `
      <div class="rc-view-switcher" role="tablist" aria-label="${escapeHtml(L.modalTitle || 'Audit Dashboard Sections')}">
        ${mainTab('overview', L.tabOverview || 'Overview', null, 0)}
        ${mainTab('evidence', L.tabEvidence || 'Evidence Explorer', stdFindings.length, blockWarnCount)}
        ${mainTab('references', L.tabReferences || 'References', s.total_references || 0, (s.suspicious_count || 0))}
        ${mainTab('citations', L.tabCitations || 'Citations & Forensics', citationsIssueCount, ccIssues + anomRev)}
        ${mainTab('structure', L.tabStructure || 'Structure & Elements', structureIssueCount, strDefs + absMajor + crIssues)}
        ${mainTab('integrity', L.tabIntegrity || 'Ethics, Stats & Integrity', integrityIssueCount, (statSum.deficiencies_count || 0) + (ethicsSum.verification_required_count || 0) + imgAlertCnt)}
        ${mainTab('revisions', L.tabRevisions || 'Revisions & Policy', revisionsIssueCount, polWarn + (revSum.new_issues_count || 0))}
        ${mainTab('analytics', L.tabAnalytics || 'Journal Analytics', null, 0)}
      </div>
    `;

    const score = Math.max(0, Math.min(100, s.integrity_score || 0));
    const bannerHtml = `
      <div class="rc-pkp-notice rc-pkp-notice--${escapeHtml(recLevel)}">
        <span><strong>${escapeHtml(recText)}</strong></span>
        <span class="rc-score-inline">
          <span>${escapeHtml(L.integrityScore || 'Score')}: ${score}%</span>
          <span class="rc-score-track"><span style="width:${score}%"></span></span>
        </span>
      </div>
      ${viewSwitcherHtml}
    `;

    if (state.activeView === 'overview') {
      const subPills = `
        <div class="rc-subpills" role="tablist">
          <button type="button" class="rc-subpill ${state.subTabOverview === 'overview' ? 'is-active' : ''}" data-rc-sub-ov="overview">${escapeHtml(L.tabOverview || 'Overview & Scores')}</button>
          <button type="button" class="rc-subpill ${state.subTabOverview === 'feedback' ? 'is-active' : ''}" data-rc-sub-ov="feedback">${escapeHtml(L.subTabFeedback || 'Author Feedback Assistant')}</button>
        </div>
      `;
      return bannerHtml + subPills + (state.subTabOverview === 'feedback' ? renderFeedbackAssistantPanelHtml(report) : renderOverviewPanelHtml(report));
    }
    if (state.activeView === 'evidence') {
      return bannerHtml + renderEvidenceExplorerPanelHtml(report);
    }
    if (state.activeView === 'analytics') {
      return bannerHtml + renderAnalyticsPanelHtml();
    }
    if (state.activeView === 'citations') {
      const subPills = `
        <div class="rc-subpills" role="tablist">
          ${hasContext ? `<button type="button" class="rc-subpill ${state.subTabCitations === 'context' ? 'is-active' : ''}" data-rc-sub-cit="context">${escapeHtml(L.viewCitationContext || 'Citation Context')}</button>` : ''}
          ${hasAnom ? `<button type="button" class="rc-subpill ${state.subTabCitations === 'anomalies' ? 'is-active' : ''}" data-rc-sub-cit="anomalies">${escapeHtml(L.viewAnomalies || 'Bibliographic Anomalies')}</button>` : ''}
          ${hasForensics ? `<button type="button" class="rc-subpill ${state.subTabCitations === 'forensics' ? 'is-active' : ''}" data-rc-sub-cit="forensics">${escapeHtml(L.viewForensics || 'Integrity & Forensics')}</button>` : ''}
        </div>
      `;
      let inner = '';
      if (state.subTabCitations === 'anomalies' && hasAnom) inner = renderAnomalyPanelHtml(report);
      else if (state.subTabCitations === 'forensics' && hasForensics) inner = renderForensicsPanelHtml(report);
      else if (hasContext) inner = renderCitationContextPanelHtml(report);
      else if (hasForensics) inner = renderForensicsPanelHtml(report);
      return bannerHtml + subPills + inner;
    }
    if (state.activeView === 'structure') {
      const subPills = `
        <div class="rc-subpills" role="tablist">
          ${hasStructure ? `<button type="button" class="rc-subpill ${state.subTabStructure === 'structure' ? 'is-active' : ''}" data-rc-sub-str="structure">${escapeHtml(L.viewManuscriptStructure || 'Manuscript Structure')}</button>` : ''}
          ${hasAbstract ? `<button type="button" class="rc-subpill ${state.subTabStructure === 'abstract' ? 'is-active' : ''}" data-rc-sub-str="abstract">${escapeHtml(L.viewAbstractConsistency || 'Abstract Consistency')}</button>` : ''}
          ${crEnabled ? `<button type="button" class="rc-subpill ${state.subTabStructure === 'elements' ? 'is-active' : ''}" data-rc-sub-str="elements">${escapeHtml(L.viewElements || 'In-Text Elements')}</button>` : ''}
        </div>
      `;
      let inner = '';
      if (state.subTabStructure === 'abstract' && hasAbstract) inner = renderAbstractConsistencyPanelHtml(report);
      else if (state.subTabStructure === 'elements' && crEnabled) inner = renderCrossReferencesPanelHtml(report);
      else if (hasStructure) inner = renderStructurePanelHtml(report);
      else if (crEnabled) inner = renderCrossReferencesPanelHtml(report);
      return bannerHtml + subPills + inner;
    }
    if (state.activeView === 'integrity') {
      const subPills = `
        <div class="rc-subpills" role="tablist">
          ${hasEthics ? `<button type="button" class="rc-subpill ${state.subTabIntegrity === 'ethics' ? 'is-active' : ''}" data-rc-sub-int="ethics">${escapeHtml(L.viewEthicsCompliance || 'Ethics & Compliance')}</button>` : ''}
          ${hasStat ? `<button type="button" class="rc-subpill ${state.subTabIntegrity === 'statistics' ? 'is-active' : ''}" data-rc-sub-int="statistics">${escapeHtml(L.viewStatisticalAudit || 'Statistical Audit')}</button>` : ''}
          ${hasImages ? `<button type="button" class="rc-subpill ${state.subTabIntegrity === 'images' ? 'is-active' : ''}" data-rc-sub-int="images">${escapeHtml(L.viewImageIntegrity || 'Image Integrity')}</button>` : ''}
          ${hasReuse ? `<button type="button" class="rc-subpill ${state.subTabIntegrity === 'reuse' ? 'is-active' : ''}" data-rc-sub-int="reuse">${escapeHtml(L.viewTextReuse || 'Internal Similarity')}</button>` : ''}
        </div>
      `;
      let inner = '';
      if (state.subTabIntegrity === 'statistics' && hasStat) inner = renderStatisticalAuditPanelHtml(report);
      else if (state.subTabIntegrity === 'images' && hasImages) inner = renderImageIntegrityPanelHtml(report);
      else if (state.subTabIntegrity === 'reuse' && hasReuse) inner = renderTextReusePanelHtml(report);
      else if (hasEthics) inner = renderEthicsCompliancePanelHtml(report);
      else if (hasStat) inner = renderStatisticalAuditPanelHtml(report);
      return bannerHtml + subPills + inner;
    }
    if (state.activeView === 'revisions') {
      const subPills = `
        <div class="rc-subpills" role="tablist">
          <button type="button" class="rc-subpill ${state.subTabRevisions === 'revisions' ? 'is-active' : ''}" data-rc-sub-rev="revisions">${escapeHtml(L.viewRevisions || 'History & Revisions')}</button>
          ${hasPolicy ? `<button type="button" class="rc-subpill ${state.subTabRevisions === 'policy' ? 'is-active' : ''}" data-rc-sub-rev="policy">${escapeHtml(L.viewJournalPolicy || 'Journal Policy')}</button>` : ''}
        </div>
      `;
      let inner = '';
      if (state.subTabRevisions === 'policy' && hasPolicy) {
        inner = renderPolicyPanelHtml(report);
      } else {
        inner = renderAuditHistoryHtml() + (hasRev ? renderRevisionPanelHtml(report) : `<div class="rc-state-box">${escapeHtml(L.revNoChanges || 'Audit at least two submission file revisions to inspect side-by-side diffs.')}</div>`);
      }
      return bannerHtml + subPills + inner;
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

  function renderActivePolicyPreviewHtml() {
    const pol = state.activePolicy || (state.report && state.report.editorial_policy ? {
      policy_name: state.report.editorial_policy.policy_meta && state.report.editorial_policy.policy_meta.policy_name,
      template_id: state.report.editorial_policy.policy_meta && state.report.editorial_policy.policy_meta.template_id,
      version_number: state.report.editorial_policy.policy_meta && state.report.editorial_policy.policy_meta.version_number,
      policy_hash: state.report.editorial_policy.policy_meta && state.report.editorial_policy.policy_meta.policy_hash,
      context_id: state.report.editorial_policy.policy_meta && state.report.editorial_policy.policy_meta.context_id,
      rules: null,
      rules_evaluated: state.report.editorial_policy.rules_evaluated || [],
    } : null);
    if (!pol) {
      return `<div class="rc-alert-box" style="margin-bottom:12px">${escapeHtml(isAr ? 'لم يتم تحميل بيانات السياسة بعد.' : 'Policy details not loaded yet.')}</div>`;
    }
    const rulesObj = pol.rules && typeof pol.rules === 'object' ? pol.rules : null;
    let rowsHtml = '';
    if (rulesObj) {
      rowsHtml = Object.keys(rulesObj).map((rk) => {
        const cfgRule = rulesObj[rk] || {};
        const enabled = cfgRule.enabled !== false;
        const sev = cfgRule.severity || 'recommendation';
        const copyCfg = Object.assign({}, cfgRule);
        delete copyCfg.enabled;
        delete copyCfg.severity;
        return `<tr class="rc-row">
          <td><strong>${escapeHtml(rk)}</strong></td>
          <td><span class="rc-badge ${enabled ? 'rc-badge-verified' : 'rc-badge-unverified'}">${escapeHtml(enabled ? (isAr ? 'مفعّلة' : 'Enabled') : (isAr ? 'معطّلة' : 'Disabled'))}</span></td>
          <td>${escapeHtml(sev)}</td>
          <td><code>${escapeHtml(JSON.stringify(copyCfg))}</code></td>
        </tr>`;
      }).join('');
    } else if (Array.isArray(pol.rules_evaluated)) {
      rowsHtml = pol.rules_evaluated.map((r) => `<tr class="rc-row">
        <td><strong>${escapeHtml(isAr ? (r.title_ar || r.title_en || r.rule_key) : (r.title_en || r.rule_key))}</strong></td>
        <td><span class="rc-badge ${r.status === 'disabled' ? 'rc-badge-unverified' : 'rc-badge-verified'}">${escapeHtml(r.status || 'active')}</span></td>
        <td>${escapeHtml(r.severity || 'recommendation')}</td>
        <td><code>${escapeHtml(JSON.stringify(r.expected_rule || {}))}</code></td>
      </tr>`).join('');
    }
    return `
      <div class="rc-card" style="margin-bottom:12px">
        <div class="rc-card__head">
          <span>${escapeHtml(isAr ? 'السياسة التحريرية المختارة:' : 'Selected Editorial Policy:')} ${escapeHtml(pol.policy_name || pol.template_id || 'standard_peer_review')}</span>
          <span>v${escapeHtml(pol.version_number || 1)} &middot; ${escapeHtml(pol.template_id || 'standard_peer_review')} &middot; Context #${escapeHtml(pol.context_id || 0)}</span>
        </div>
        <div class="rc-table-wrap">
          <table class="rc-pkp-table" style="font-size:12px">
            <thead><tr><th>${escapeHtml(isAr ? 'القاعدة' : 'Rule')}</th><th>${escapeHtml(isAr ? 'الحالة' : 'State')}</th><th>${escapeHtml(isAr ? 'المستوى' : 'Severity')}</th><th>${escapeHtml(isAr ? 'الضوابط المعتمدة' : 'Configured Limits')}</th></tr></thead>
            <tbody>${rowsHtml}</tbody>
          </table>
        </div>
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
    if (state.showActivePolicy) {
      bodyHtml += renderActivePolicyPreviewHtml();
    }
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
            ${(state.activePolicy || (state.report && state.report.editorial_policy)) ? `<button type="button" class="rc-pkp-btn" id="rcTogglePolicyBtn">${escapeHtml(state.showActivePolicy ? (L.hideActivePolicy || 'Hide Policy') : (L.viewActivePolicy || 'View Selected Policy'))}</button>` : ''}
            ${state.report ? `<button type="button" class="rc-pkp-btn" id="rcSyncCitationsBtn" ${state.syncing ? 'disabled' : ''}>${escapeHtml(state.syncing ? (L.syncingCitations || 'Syncing...') : (L.syncCitationsBtn || 'Sync to OJS Citations'))}</button>` : ''}
            ${state.report ? `<button type="button" class="rc-pkp-btn" id="rcCopyEnrichedBtn">${escapeHtml(L.copyEnrichedRefs || 'Copy Refs with DOI')}</button>` : ''}
            ${state.report ? `<button type="button" class="rc-pkp-btn" id="rcCopyNotesBtn">${escapeHtml(L.copyAuthorNotes || 'Copy Author Notes')}</button>` : ''}
            ${state.report ? `<a class="rc-pkp-btn" href="${escapeHtml(buildExportUrl('csv'))}">${escapeHtml(L.exportCsv || 'Export CSV')}</a>` : ''}
            ${state.report ? `<a class="rc-pkp-btn" href="${escapeHtml(buildExportUrl('pdf'))}" target="_blank" rel="noopener noreferrer">${escapeHtml(L.exportPdf || 'Export PDF')}</a>` : ''}
            ${state.report ? `<a class="rc-pkp-btn" href="${escapeHtml(buildExportUrl('html'))}" target="_blank" rel="noopener noreferrer">${escapeHtml(L.export || 'Print / HTML')}</a>` : ''}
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

    const togglePolicyBtn = backdrop.querySelector('#rcTogglePolicyBtn');
    if (togglePolicyBtn) {
      togglePolicyBtn.addEventListener('click', () => {
        state.showActivePolicy = !state.showActivePolicy;
        renderModal();
      });
    }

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

    const tabButtons = Array.from(backdrop.querySelectorAll('.rc-view-switcher [data-rc-view]'));
    tabButtons.forEach((btn, idx) => {
      btn.addEventListener('click', () => {
        state.activeView = btn.getAttribute('data-rc-view') || 'overview';
        if (state.activeView === 'analytics' && state.activeSubmissionId && !state.journalAnalytics) {
          fetchJournalAnalytics(state.activeSubmissionId);
        }
        renderModal();
      });
      btn.addEventListener('keydown', (e) => {
        if (!['ArrowLeft', 'ArrowRight', 'Home', 'End'].includes(e.key)) return;
        e.preventDefault();
        const dirStep = cfg.isRtl ? (e.key === 'ArrowLeft' ? 1 : -1) : (e.key === 'ArrowRight' ? 1 : -1);
        let nextIdx = idx;
        if (e.key === 'Home') nextIdx = 0;
        else if (e.key === 'End') nextIdx = tabButtons.length - 1;
        else nextIdx = (idx + dirStep + tabButtons.length) % tabButtons.length;
        const targetBtn = tabButtons[nextIdx];
        if (targetBtn) {
          state.activeView = targetBtn.getAttribute('data-rc-view') || 'overview';
          if (state.activeView === 'analytics' && state.activeSubmissionId && !state.journalAnalytics) {
            fetchJournalAnalytics(state.activeSubmissionId);
          }
          renderModal();
          const fresh = document.querySelector(`.rc-view-switcher [data-rc-view="${state.activeView}"]`);
          if (fresh) fresh.focus();
        }
      });
    });

    backdrop.querySelectorAll('.rc-card [data-rc-view]').forEach((btn) => {
      btn.addEventListener('click', () => {
        state.activeView = btn.getAttribute('data-rc-view') || 'overview';
        renderModal();
      });
    });

    backdrop.querySelectorAll('[data-rc-sub-cit]').forEach((btn) => {
      btn.addEventListener('click', () => { state.subTabCitations = btn.getAttribute('data-rc-sub-cit') || 'context'; renderModal(); });
    });
    backdrop.querySelectorAll('[data-rc-sub-str]').forEach((btn) => {
      btn.addEventListener('click', () => { state.subTabStructure = btn.getAttribute('data-rc-sub-str') || 'structure'; renderModal(); });
    });
    backdrop.querySelectorAll('[data-rc-sub-int]').forEach((btn) => {
      btn.addEventListener('click', () => { state.subTabIntegrity = btn.getAttribute('data-rc-sub-int') || 'ethics'; renderModal(); });
    });
    backdrop.querySelectorAll('[data-rc-sub-rev]').forEach((btn) => {
      btn.addEventListener('click', () => { state.subTabRevisions = btn.getAttribute('data-rc-sub-rev') || 'revisions'; renderModal(); });
    });
    backdrop.querySelectorAll('[data-rc-sub-ov]').forEach((btn) => {
      btn.addEventListener('click', () => { state.subTabOverview = btn.getAttribute('data-rc-sub-ov') || 'overview'; renderModal(); });
    });
    backdrop.querySelectorAll('[data-rc-fb-filter]').forEach((btn) => {
      btn.addEventListener('click', () => { state.feedbackFilter = btn.getAttribute('data-rc-fb-filter') || 'all'; renderModal(); });
    });
    backdrop.querySelectorAll('[data-rc-fb-edit]').forEach((ta) => {
      ta.addEventListener('input', (e) => {
        const k = ta.getAttribute('data-rc-fb-edit');
        if (k) state.feedbackDraftEdits[k] = e.target.value;
      });
    });
    backdrop.querySelectorAll('[data-rc-fb-decide]').forEach((btn) => {
      btn.addEventListener('click', () => {
        const status = btn.getAttribute('data-rc-fb-decide');
        const key = btn.getAttribute('data-rc-fb-key');
        const items = (state.report && state.report.editorial_feedback && Array.isArray(state.report.editorial_feedback.items)) ? state.report.editorial_feedback.items : [];
        const target = items.find((i) => i.item_key === key);
        if (key && status && target) saveFeedbackDecisionApi(key, status, target);
      });
    });
    const fbCopyApp = backdrop.querySelector('#rcFbCopyApprovedBtn');
    if (fbCopyApp && state.report && state.report.editorial_feedback && state.report.editorial_feedback.copy_ready) {
      fbCopyApp.addEventListener('click', () => {
        const c = state.report.editorial_feedback.copy_ready;
        const txt = isAr ? (c.approved_only_ar || c.approved_only_en || '') : (c.approved_only_en || '');
        if (txt && navigator.clipboard) navigator.clipboard.writeText(txt);
      });
    }
    const fbCopyFull = backdrop.querySelector('#rcFbCopyFullBtn');
    if (fbCopyFull && state.report && state.report.editorial_feedback && state.report.editorial_feedback.copy_ready) {
      fbCopyFull.addEventListener('click', () => {
        const c = state.report.editorial_feedback.copy_ready;
        const txt = isAr ? (c.full_draft_ar || c.full_draft_en || '') : (c.full_draft_en || '');
        if (txt && navigator.clipboard) navigator.clipboard.writeText(txt);
      });
    }

    backdrop.querySelectorAll('[data-rc-ev-sev]').forEach((btn) => {
      btn.addEventListener('click', () => { state.evidenceSeverity = btn.getAttribute('data-rc-ev-sev') || 'all'; renderModal(); });
    });
    const evModSel = backdrop.querySelector('#rcEvModuleSelect');
    if (evModSel) {
      evModSel.addEventListener('change', (e) => { state.evidenceModule = e.target.value || 'all'; renderModal(); });
    }
    const evSearch = backdrop.querySelector('#rcEvSearchInput');
    if (evSearch) {
      evSearch.addEventListener('input', (e) => {
        state.evidenceSearch = e.target.value;
        renderModal();
        const fresh = document.getElementById('rcEvSearchInput');
        if (fresh) { fresh.focus(); const len = fresh.value.length; fresh.setSelectionRange(len, len); }
      });
    }
    backdrop.querySelectorAll('[data-rc-ev-resolve]').forEach((chk) => {
      chk.addEventListener('change', () => {
        const k = chk.getAttribute('data-rc-ev-resolve');
        if (!k) return;
        state.resolvedFindings[k] = Boolean(chk.checked);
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

    backdrop.querySelectorAll('[data-rc-ctx-filter]').forEach((btn) => {
      btn.addEventListener('click', () => {
        state.contextFilter = btn.getAttribute('data-rc-ctx-filter') || 'all';
        renderModal();
      });
    });

    backdrop.querySelectorAll('[data-rc-ctx-toggle]').forEach((btn) => {
      btn.addEventListener('click', () => {
        const key = btn.getAttribute('data-rc-ctx-toggle');
        if (!key) return;
        state.expandedContexts[key] = !state.expandedContexts[key];
        renderModal();
      });
    });

    backdrop.querySelectorAll('[data-rc-stat-filter]').forEach((btn) => {
      btn.addEventListener('click', () => {
        state.statFilter = btn.getAttribute('data-rc-stat-filter') || 'all';
        renderModal();
      });
    });

    const statSearchInput = backdrop.querySelector('#rcStatSearchInput');
    if (statSearchInput) {
      statSearchInput.addEventListener('input', (e) => {
        state.statSearch = e.target.value;
        renderModal();
        const freshInput = document.getElementById('rcStatSearchInput');
        if (freshInput) {
          freshInput.focus();
          const len = freshInput.value.length;
          freshInput.setSelectionRange(len, len);
        }
      });
    }

    backdrop.querySelectorAll('[data-rc-ethics-filter]').forEach((btn) => {
      btn.addEventListener('click', () => {
        state.ethicsFilter = btn.getAttribute('data-rc-ethics-filter') || 'all';
        renderModal();
      });
    });

    const ethicsSearchInput = backdrop.querySelector('#rcEthicsSearchInput');
    if (ethicsSearchInput) {
      ethicsSearchInput.addEventListener('input', (e) => {
        state.ethicsSearch = e.target.value;
        renderModal();
        const freshInput = document.getElementById('rcEthicsSearchInput');
        if (freshInput) {
          freshInput.focus();
          const len = freshInput.value.length;
          freshInput.setSelectionRange(len, len);
        }
      });
    }

    backdrop.querySelectorAll('[data-rc-image-filter]').forEach((btn) => {
      btn.addEventListener('click', () => {
        state.imageFilter = btn.getAttribute('data-rc-image-filter') || 'all';
        renderModal();
      });
    });

    const imageSearchInput = backdrop.querySelector('#rcImageSearchInput');
    if (imageSearchInput) {
      imageSearchInput.addEventListener('input', (e) => {
        state.imageSearch = e.target.value;
        renderModal();
        const freshInput = document.getElementById('rcImageSearchInput');
        if (freshInput) {
          freshInput.focus();
          const len = freshInput.value.length;
          freshInput.setSelectionRange(len, len);
        }
      });
    }

    backdrop.querySelectorAll('[data-rc-abs-filter]').forEach((btn) => {
      btn.addEventListener('click', () => {
        state.abstractFilter = btn.getAttribute('data-rc-abs-filter') || 'all';
        renderModal();
      });
    });

    const absSearchInput = backdrop.querySelector('#rcAbsSearchInput');
    if (absSearchInput) {
      absSearchInput.addEventListener('input', (e) => {
        state.abstractSearch = e.target.value;
        renderModal();
        const freshInput = document.getElementById('rcAbsSearchInput');
        if (freshInput) {
          freshInput.focus();
          const len = freshInput.value.length;
          freshInput.setSelectionRange(len, len);
        }
      });
    }

    backdrop.querySelectorAll('[data-rc-str-filter]').forEach((btn) => {
      btn.addEventListener('click', () => {
        state.structureFilter = btn.getAttribute('data-rc-str-filter') || 'all';
        renderModal();
      });
    });

    const strSearchInput = backdrop.querySelector('#rcStrSearchInput');
    if (strSearchInput) {
      strSearchInput.addEventListener('input', (e) => {
        state.structureSearch = e.target.value;
        renderModal();
        const freshInput = document.getElementById('rcStrSearchInput');
        if (freshInput) {
          freshInput.focus();
          const len = freshInput.value.length;
          freshInput.setSelectionRange(len, len);
        }
      });
    }

    backdrop.querySelectorAll('[data-rc-reuse-filter]').forEach((btn) => {
      btn.addEventListener('click', () => {
        state.reuseFilter = btn.getAttribute('data-rc-reuse-filter') || 'all';
        renderModal();
      });
    });

    const reuseSearchInput = backdrop.querySelector('#rcReuseSearchInput');
    if (reuseSearchInput) {
      reuseSearchInput.addEventListener('input', (e) => {
        state.reuseSearch = e.target.value;
        renderModal();
        const freshInput = document.getElementById('rcReuseSearchInput');
        if (freshInput) {
          freshInput.focus();
          const len = freshInput.value.length;
          freshInput.setSelectionRange(len, len);
        }
      });
    }

    backdrop.querySelectorAll('[data-rc-anom-filter]').forEach((btn) => {
      btn.addEventListener('click', () => {
        state.anomalyFilter = btn.getAttribute('data-rc-anom-filter') || 'all';
        renderModal();
      });
    });

    const anomSearchInput = backdrop.querySelector('#rcAnomSearchInput');
    if (anomSearchInput) {
      anomSearchInput.addEventListener('input', (e) => {
        state.anomalySearch = e.target.value;
        renderModal();
        const freshInput = document.getElementById('rcAnomSearchInput');
        if (freshInput) {
          freshInput.focus();
          const len = freshInput.value.length;
          freshInput.setSelectionRange(len, len);
        }
      });
    }

    backdrop.querySelectorAll('[data-rc-policy-filter]').forEach((btn) => {
      btn.addEventListener('click', () => {
        state.policyFilter = btn.getAttribute('data-rc-policy-filter') || 'all';
        renderModal();
      });
    });

    const policySearchInput = backdrop.querySelector('#rcPolicySearchInput');
    if (policySearchInput) {
      policySearchInput.addEventListener('input', (e) => {
        state.policySearch = e.target.value;
        renderModal();
        const freshInput = document.getElementById('rcPolicySearchInput');
        if (freshInput) {
          freshInput.focus();
          const len = freshInput.value.length;
          freshInput.setSelectionRange(len, len);
        }
      });
    }

    backdrop.querySelectorAll('[data-rc-rev-tab]').forEach((btn) => {
      btn.addEventListener('click', () => {
        state.revisionTab = btn.getAttribute('data-rc-rev-tab') || 'issues';
        renderModal();
      });
    });

    const ctxSearchInput = backdrop.querySelector('#rcCtxSearchInput');
    if (ctxSearchInput) {
      ctxSearchInput.addEventListener('input', (e) => {
        state.contextSearch = e.target.value;
        renderModal();
        const freshInput = document.getElementById('rcCtxSearchInput');
        if (freshInput) {
          freshInput.focus();
          const len = freshInput.value.length;
          freshInput.setSelectionRange(len, len);
        }
      });
    }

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

    backdrop.querySelectorAll('[data-rc-approve-fix]').forEach((chk) => {
      chk.addEventListener('change', () => {
        const key = chk.getAttribute('data-rc-approve-fix');
        if (!key) return;
        state.approvedFixes[key] = Boolean(chk.checked);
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
      state.activeView = 'overview';
      state.journalAnalytics = null;
      state.resolvedFindings = {};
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
