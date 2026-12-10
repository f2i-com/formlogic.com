/*
 * The FormLogic Backups page. It runs in OAIY Desktop's sandboxed plugin frame, with no network and no storage:
 * everything goes through `window.PluginHost.command` to the plugin.
 *
 * Confirmations and the twelve-word recovery seed stay right inside this UI (no native OS confirm boxes).
 * Only file/folder pickers (`Save copy…`, `Choose a folder…`) open OS file pickers. Names from FormLogic
 * go on the page as text, never as markup.
 */
(function () {
  'use strict';

  var HOST = window.PluginHost;
  if (!HOST) {
    document.body.textContent = 'Open this page in OAIY Desktop.';
    return;
  }

  var PAGE = 100;
  var MOST_AT_ONCE = 500;
  var NOTHING_CHANGED = 'Nothing was changed.';
  var SVG_NS = 'http://www.w3.org/2000/svg';

  var status = null;
  var currentLink = null;
  var currentSettings = { enabled: false, everyHours: 24, keep: 7 };
  var allSources = [];
  var backupsSnapshot = null;
  var pendingSeed = null;
  var seedHidden = false;
  var modalResolver = null;
  var modalReturnFocus = null;
  var activeFilter = 'all';
  var shown = PAGE;
  var busy = false;
  var refreshing = false;
  var loadingSources = false;
  var wasRunningInBackground = false;

  function $(id) { return document.getElementById(id); }

  function show(id, yes) {
    var el = $(id);
    if (el) el.hidden = !yes;
  }

  function element(tag, className, text) {
    var made = document.createElement(tag);
    if (className) made.className = className;
    if (text !== undefined) made.textContent = text;
    return made;
  }

  function svgIcon(kind) {
    var svg = document.createElementNS(SVG_NS, 'svg');
    svg.setAttribute('viewBox', '0 0 24 24');
    svg.setAttribute('width', '15');
    svg.setAttribute('height', '15');
    svg.setAttribute('fill', 'none');
    svg.setAttribute('stroke', 'currentColor');
    svg.setAttribute('stroke-width', '2');
    svg.setAttribute('stroke-linecap', 'round');
    svg.setAttribute('stroke-linejoin', 'round');
    svg.setAttribute('aria-hidden', 'true');
    function add(tag, attrs) {
      var node = document.createElementNS(SVG_NS, tag);
      Object.keys(attrs).forEach(function (k) { node.setAttribute(k, attrs[k]); });
      svg.appendChild(node);
    }
    if (kind === 'app') {
      add('rect', { x: '3', y: '3', width: '7', height: '7', rx: '1.5' });
      add('rect', { x: '14', y: '3', width: '7', height: '7', rx: '1.5' });
      add('rect', { x: '14', y: '14', width: '7', height: '7', rx: '1.5' });
      add('rect', { x: '3', y: '14', width: '7', height: '7', rx: '1.5' });
    } else if (kind === 'form') {
      add('path', { d: 'M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z' });
      add('polyline', { points: '14 2 14 8 20 8' });
      add('line', { x1: '8', y1: '13', x2: '16', y2: '13' });
      add('line', { x1: '8', y1: '17', x2: '13', y2: '17' });
    } else {
      add('polyline', { points: '20 6 9 17 4 12' });
    }
    return svg;
  }

  function hostToast(kind, text) {
    if (typeof HOST.toast === 'function' && text) {
      try { HOST.toast(kind, text).catch(function () {}); } catch (_) { /* optional */ }
    }
  }

  function say(kind, text, opts) {
    var box = $('fb-said');
    var label = $('fb-said-text');
    var spin = $('fb-said-spin');
    var pluginsBtn = $('fb-open-plugins');
    box.hidden = !text;
    box.className = 'fb-banner' + (kind ? ' is-' + kind : '');
    label.textContent = text || '';
    spin.hidden = !(opts && opts.spinning);
    pluginsBtn.hidden = !(opts && opts.offerPlugins && typeof HOST.navigate === 'function');
  }

  function isNotRunningMessage(message) {
    return /connector is not available|not started yet|not running/i.test(message);
  }

  function words(error) {
    var message = error && error.message ? error.message : String(error);
    if (isNotRunningMessage(message)) {
      return 'The plugin is not running. Open Plugins in OAIY to trust and start FormLogic Backups.';
    }
    return message;
  }

  function call(name, payload) {
    return HOST.command(name, payload === undefined ? {} : payload);
  }

  function pause(ms) {
    return new Promise(function (done) { setTimeout(done, ms); });
  }

  /** Waits for a job, as long as the person takes to answer its window. */
  function finished(started, step) {
    function look() {
      return call('jobs.get', { id: started.jobId }).then(function (job) {
        if (job.state === 'done') return job.result;
        if (job.state === 'failed') throw new Error(job.message || 'That did not work.');
        if (job.message && step) step(job.message);
        return pause(650).then(look);
      });
    }
    return look();
  }

  /** Runs a job from a button: one at a time, and whatever it says is said on the page. */
  function act(name, payload, opening, closing) {
    if (busy) return Promise.resolve();
    busy = true;
    paint();
    say('', opening, { spinning: true });
    return call(name, payload)
      .then(function (started) {
        return finished(started, function (text) { say('', text, { spinning: true }); });
      })
      .then(function (result) {
        var fellShort = result && (result.stopped || result.failedTotal);
        var message = typeof closing === 'function' ? closing(result) : closing;
        say(fellShort ? 'bad' : 'good', message);
        hostToast(fellShort ? 'error' : 'success', message);
        return result;
      })
      .catch(function (error) {
        var raw = error && error.message ? error.message : String(error);
        var text = words(error);
        var cancelled = text === NOTHING_CHANGED;
        say(cancelled ? '' : 'bad', text, { offerPlugins: isNotRunningMessage(raw) });
        if (!cancelled) hostToast('error', text);
      })
      .then(function () {
        busy = false;
        return refresh();
      });
  }

  function when(iso) {
    if (!iso) return '';
    var date = new Date(iso);
    return isNaN(date.getTime()) ? String(iso) : date.toLocaleString();
  }

  function relativeTime(iso) {
    if (!iso) return '';
    var date = new Date(iso);
    if (isNaN(date.getTime())) return String(iso);
    var diffSec = Math.round((date.getTime() - Date.now()) / 1000);
    var abs = Math.abs(diffSec);
    var future = diffSec > 0;
    if (abs < 45) return future ? 'due now' : 'just now';
    var mins = Math.round(abs / 60);
    if (mins < 60) return future ? 'in ' + mins + 'm' : mins + 'm ago';
    var hrs = Math.round(mins / 60);
    if (hrs < 36) return future ? 'in ' + hrs + 'h' : hrs + 'h ago';
    var days = Math.round(hrs / 24);
    return future ? 'in ' + days + 'd' : days + 'd ago';
  }

  function size(bytes) {
    if (!bytes || bytes <= 0) return '0 KB';
    if (bytes >= 1073741824) return (bytes / 1073741824).toFixed(2) + ' GB';
    if (bytes >= 1048576) return (bytes / 1048576).toFixed(1) + ' MB';
    return Math.max(1, Math.round(bytes / 1024)) + ' KB';
  }

  function formatCounts(counts) {
    if (!counts || typeof counts !== 'object' || Array.isArray(counts)) return '';
    var parts = [];
    Object.keys(counts).forEach(function (key) {
      var val = counts[key];
      if (typeof val !== 'number' || val <= 0) return;
      var label = key.replace(/([a-z])([A-Z])/g, '$1 $2').toLowerCase();
      if (val === 1 && label.endsWith('s')) label = label.slice(0, -1);
      parts.push(val + ' ' + label);
    });
    return parts.slice(0, 3).join(', ');
  }

  function setStepState(id, num, done, active) {
    var el = $(id);
    if (!el) return;
    el.textContent = '';
    if (done) {
      el.className = 'fb-step is-done';
      el.appendChild(svgIcon('check'));
    } else {
      el.className = 'fb-step' + (active ? ' is-active' : '');
      el.textContent = String(num);
    }
  }

  function setChip(id, text, kind) {
    var el = $(id);
    if (!el) return;
    el.hidden = !text;
    el.textContent = text || '';
    el.className = 'fb-chip' + (kind ? ' is-' + kind : '');
  }

  function scheduleDirty() {
    var enabled = $('fb-enabled').checked;
    var every = Math.min(720, Math.max(1, Number($('fb-every').value) || 1));
    var keep = Math.min(365, Math.max(1, Number($('fb-keep').value) || 1));
    return enabled !== !!currentSettings.enabled || every !== Number(currentSettings.everyHours) || keep !== Number(currentSettings.keep);
  }

  function updateStats() {
    if (status) {
      var relink = status.state === 'needs-link' && status.linked;
      if (!status.linked) {
        $('fb-stat-conn').textContent = 'Not linked';
        $('fb-stat-conn-sub').textContent = 'Connect to a FormLogic server';
      } else if (relink) {
        $('fb-stat-conn').textContent = 'Reconnect needed';
        $('fb-stat-conn-sub').textContent = (currentLink && currentLink.server) || 'Link revoked';
      } else if (status.state === 'not-offered') {
        $('fb-stat-conn').textContent = 'Disabled on server';
        $('fb-stat-conn-sub').textContent = 'Enable DATA_NODES';
      } else if (!status.approved) {
        $('fb-stat-conn').textContent = 'Pending approval';
        $('fb-stat-conn-sub').textContent = (currentLink && currentLink.server) || 'Approve in FormLogic';
      } else {
        $('fb-stat-conn').textContent = 'Connected';
        $('fb-stat-conn-sub').textContent = (currentLink && (currentLink.accountEmail || currentLink.server)) || 'Approved data node';
      }

      if (status.hasKey) {
        $('fb-stat-key').textContent = status.keyId || 'Active';
        $('fb-stat-key-sub').textContent = 'Ready to seal & open';
      } else {
        $('fb-stat-key').textContent = 'Not set up';
        $('fb-stat-key-sub').textContent = 'Create or enter 12 words';
      }
    }

    if (backupsSnapshot) {
      var total = backupsSnapshot.total || 0;
      $('fb-stat-vault').textContent = total + (total === 1 ? ' backup' : ' backups');
      var whereLabel = backupsSnapshot.folder
        ? (status && status.folderMissing ? 'Folder missing' : 'Custom folder')
        : 'Plugin folder';
      $('fb-stat-vault-sub').textContent = size(backupsSnapshot.totalBytes || 0) + ' · ' + whereLabel;
    }

    if (currentSettings.enabled) {
      $('fb-stat-sched').textContent = 'Every ' + currentSettings.everyHours + 'h';
      var nextIso = backupsSnapshot && backupsSnapshot.nextScheduledAt;
      $('fb-stat-sched-sub').textContent = 'Keep ' + currentSettings.keep + (nextIso ? ' · Next ' + relativeTime(nextIso) : '');
    } else {
      $('fb-stat-sched').textContent = 'Off';
      $('fb-stat-sched-sub').textContent = 'Manual backups only';
    }
  }

  function paint() {
    var running = busy || !!(status && status.running);
    var approved = !!(status && status.approved);
    var hasKey = !!(status && status.hasKey);
    var canAsk = !status || status.canAsk !== false;
    var folderMissing = !!(status && status.folderMissing);
    var readyToRun = approved && hasKey && !folderMissing;

    $('fb-run-all').disabled = running || !readyToRun;
    $('fb-hero-run').disabled = running || !readyToRun;
    $('fb-sources-refresh').disabled = running || loadingSources || !approved;
    $('fb-connect-submit').disabled = running;
    $('fb-forget').disabled = running;
    $('fb-setup').disabled = running;
    $('fb-recover-submit').disabled = running;
    $('fb-use-own-folder').disabled = running;
    $('fb-offer-accept').disabled = running;
    $('fb-offer-decline').disabled = running;
    $('fb-seed-cancel').disabled = running;
    $('fb-seed-confirm').disabled = running || !pendingSeed || !$('fb-seed-saved').checked;

    Array.prototype.forEach.call(document.querySelectorAll('[data-needs-window="1"]'), function (btn) {
      btn.disabled = running || !canAsk;
    });
    if ($('fb-sched-save')) {
      $('fb-sched-save').disabled = running || !scheduleDirty();
    }

    Array.prototype.forEach.call(document.querySelectorAll('[data-action]'), function (btn) {
      var actName = btn.dataset.action;
      if (actName === 'run') {
        btn.disabled = running || !readyToRun;
      } else if (actName === 'verify') {
        btn.disabled = running || !hasKey;
      } else if (actName === 'save') {
        btn.disabled = running || !canAsk || !hasKey;
      } else if (actName === 'restore') {
        btn.disabled = running || !hasKey || !approved;
      } else if (actName === 'delete') {
        btn.disabled = running;
      } else {
        btn.disabled = running;
      }
    });

    if (!status) return;
    var pill = $('fb-state');
    var pillClass = 'is-warn';
    if (running || status.state === 'running') pillClass = 'is-busy';
    else if (status.state === 'ready') pillClass = 'is-good';
    pill.className = 'fb-pill ' + pillClass;
    pill.querySelector('b').textContent = busy ? 'Working…' : status.detail;

    // Step indicators & active-card highlight
    setStepState('fb-step-1', 1, approved, !approved);
    setStepState('fb-step-2', 2, hasKey, approved && !hasKey);
    setStepState('fb-step-3', 3, readyToRun && backupsSnapshot && backupsSnapshot.total > 0, readyToRun);

    $('fb-card-link').classList.toggle('is-focus', !approved);
    $('fb-card-key').classList.toggle('is-focus', approved && !hasKey);
    $('fb-card-sources').classList.toggle('is-focus', readyToRun && (!backupsSnapshot || backupsSnapshot.total === 0));

    updateStats();
  }

  function button(text, action, className) {
    var made = element('button', 'fb-button is-sm' + (className ? ' ' + className : ''), text);
    made.type = 'button';
    made.dataset.action = action;
    return made;
  }

  function renderSourcesList() {
    var list = $('fb-sources');
    list.textContent = '';
    var query = ($('fb-sources-filter').value || '').trim().toLowerCase();
    var filtered = allSources.filter(function (item) {
      if (!query) return true;
      return item.name.toLowerCase().indexOf(query) >= 0 || item.note.toLowerCase().indexOf(query) >= 0;
    });

    show('fb-sources-filter', allSources.length > 5);
    setChip('fb-sources-count', allSources.length > 0 ? String(allSources.length) : '', allSources.length > 0 ? 'primary' : '');

    if (!status || !status.approved) {
      $('fb-sources-empty').textContent = 'Once this computer is approved in FormLogic, your apps and standalone forms appear here.';
      show('fb-sources-empty', true);
      paint();
      return;
    }

    if (allSources.length === 0) {
      $('fb-sources-empty').textContent = loadingSources ? 'Loading apps and forms from FormLogic…' : 'This account has no apps or standalone forms yet.';
      show('fb-sources-empty', true);
      paint();
      return;
    }

    if (filtered.length === 0) {
      $('fb-sources-empty').textContent = 'No apps or forms match "' + query + '".';
      show('fb-sources-empty', true);
      paint();
      return;
    }

    show('fb-sources-empty', false);
    filtered.forEach(function (item) {
      var row = element('li');
      var wrap = element('div', 'fb-item');
      var iconBox = element('div', 'fb-item-icon is-' + item.kind);
      iconBox.appendChild(svgIcon(item.kind));
      wrap.appendChild(iconBox);

      var body = element('div', 'fb-item-body');
      var titleRow = element('div', 'fb-item-title-row');
      titleRow.appendChild(element('span', 'fb-item-name', item.name));
      titleRow.appendChild(element('span', 'fb-chip' + (item.kind === 'app' ? ' is-primary' : ' is-good'), item.note));
      body.appendChild(titleRow);
      wrap.appendChild(body);
      row.appendChild(wrap);

      var run = button('Back up', 'run');
      run.addEventListener('click', function () {
        act('backup.run', { only: [{ kind: item.kind, id: item.id, name: item.name }] }, 'Backing up "' + item.name + '"…', ranWords);
      });
      row.appendChild(run);
      list.appendChild(row);
    });
    paint();
  }

  function renderSources(sources) {
    var items = [];
    (sources.apps || []).forEach(function (app) {
      items.push({ kind: 'app', id: app.id, name: app.name, note: app.softn ? 'SoftN app' : 'App' });
    });
    (sources.forms || []).forEach(function (form) {
      if (!form.inApp) items.push({ kind: 'form', id: form.id, name: form.title, note: form.private ? 'Private form' : 'Form' });
    });
    allSources = items;
    renderSourcesList();
  }

  function loadSources() {
    if (!status || !status.approved || loadingSources) return Promise.resolve();
    loadingSources = true;
    $('fb-sources-refresh').textContent = 'Refreshing…';
    paint();
    return call('sources.list')
      .then(function (started) { return finished(started); })
      .then(renderSources)
      .catch(function (error) { say('bad', words(error)); })
      .then(function () {
        loadingSources = false;
        $('fb-sources-refresh').textContent = 'Refresh';
        renderSourcesList();
      });
  }

  function ranWords(outcome) {
    var text = outcome.saved + (outcome.saved === 1 ? ' backup saved.' : ' backups saved.');
    if (outcome.failedTotal) text += ' ' + outcome.failedTotal + ' could not be saved — see Last run below.';
    if (outcome.stopped) text = outcome.stopped;
    return text;
  }

  function renderBackup(backup) {
    var row = element('li');
    var wrap = element('div', 'fb-item');
    var kind = backup.kind === 'form' ? 'form' : 'app';
    var iconBox = element('div', 'fb-item-icon is-' + kind);
    iconBox.appendChild(svgIcon(kind));
    wrap.appendChild(iconBox);

    var body = element('div', 'fb-item-body');
    var titleRow = element('div', 'fb-item-title-row');
    titleRow.appendChild(element('span', 'fb-item-name', backup.name));
    titleRow.appendChild(element('span', 'fb-chip' + (kind === 'app' ? ' is-primary' : ' is-good'), kind === 'app' ? 'App' : 'Form'));
    titleRow.appendChild(element('span', 'fb-chip', backup.scheduled ? 'Scheduled' : 'Pinned'));
    var wrongKey = !!(status && backup.keyId && status.keyId && backup.keyId !== status.keyId);
    if (wrongKey) {
      titleRow.appendChild(element('span', 'fb-chip is-warn', 'Other key'));
    }
    body.appendChild(titleRow);

    var metaParts = [relativeTime(backup.createdAt) + ' (' + when(backup.createdAt) + ')', size(backup.bytes)];
    var countText = formatCounts(backup.counts);
    if (countText) metaParts.push(countText);
    if (backup.accountEmail) metaParts.push(backup.accountEmail);
    body.appendChild(element('small', 'fb-item-meta', metaParts.join(' · ')));

    wrap.appendChild(body);
    row.appendChild(wrap);

    var actions = element('div', 'fb-item-actions');

    var verify = button('Verify', 'verify');
    verify.title = 'Decrypt every chunk in memory to verify integrity without writing plaintext';
    verify.addEventListener('click', function () {
      act('backup.verify', { id: backup.id }, 'Verifying "' + backup.name + '"…', function (res) {
        return 'Verified "' + backup.name + '" — intact and opens with your key (SHA-256 ' + (res && res.sha256Prefix ? res.sha256Prefix + '…' : 'ok') + ').';
      });
    });

    var save = button('Save copy…', 'save');
    save.title = 'Export an unencrypted ZIP copy';
    save.addEventListener('click', function () {
      act('backup.save', { id: backup.id }, 'Choose where to save the plain copy in the file picker.', 'Plain copy saved. That ZIP is not encrypted — keep it safe.');
    });

    var restore = button('Restore', 'restore');
    restore.title = 'Restore into FormLogic as a new copy (nothing overwritten)';
    restore.addEventListener('click', function () {
      var targetServer = (currentLink && currentLink.server) || 'your connected server';
      var targetAccount = (currentLink && currentLink.accountEmail) || 'your connected account';
      var otherAccount = !!(backup.scope && currentLink && currentLink.scope && backup.scope !== currentLink.scope);
      var facts = [
        { label: 'Backup', value: backup.name },
        { label: 'Created', value: when(backup.createdAt) },
        { label: 'Destination', value: targetAccount + ' (' + targetServer + ')', mono: true },
      ];
      if (otherAccount) {
        facts.push({
          label: 'Original',
          value: (backup.accountEmail || 'unknown') + ' (' + (backup.server || 'unknown') + ')',
          mono: true,
        });
      }
      confirmDialog({
        title: otherAccount ? 'Restore backup from another account?' : 'Restore backup to FormLogic?',
        body: 'Everything in this snapshot will be uploaded as new copies. Nothing currently on FormLogic will be overwritten.',
        facts: facts,
        warning: otherAccount
          ? 'This backup came from a different FormLogic account or server. Make sure you intend to copy its contents into ' + targetAccount + '.'
          : null,
        requireCheck: otherAccount
          ? 'I understand this sends a backup from another account to ' + targetAccount
          : null,
        confirmLabel: 'Restore as new copy',
      }).then(function (ok) {
        if (!ok) return;
        act(
          'backup.restore',
          { id: backup.id, allowOtherAccount: otherAccount },
          'Restoring "' + backup.name + '" to FormLogic…',
          'Restored "' + backup.name + '" to FormLogic as a new copy.'
        );
      });
    });

    var remove = button('Delete', 'delete', 'is-danger');
    remove.addEventListener('click', function () {
      confirmDialog({
        title: 'Delete this backup?',
        body: 'This permanently removes the encrypted snapshot from this computer. This cannot be undone.',
        facts: [
          { label: 'Backup', value: backup.name },
          { label: 'Created', value: when(backup.createdAt) },
          { label: 'Size', value: size(backup.bytes) },
        ],
        confirmLabel: 'Delete backup',
        danger: true,
      }).then(function (ok) {
        if (!ok) return;
        act('backup.delete', { id: backup.id }, 'Deleting "' + backup.name + '"…', 'Deleted backup of "' + backup.name + '".');
      });
    });

    actions.appendChild(verify);
    actions.appendChild(save);
    actions.appendChild(restore);
    actions.appendChild(remove);
    row.appendChild(actions);
    return row;
  }

  function renderBackupsList() {
    if (!backupsSnapshot) return;
    var list = $('fb-backups');
    list.textContent = '';
    var all = backupsSnapshot.backups || [];
    var query = ($('fb-backups-search').value || '').trim().toLowerCase();

    var filtered = all.filter(function (b) {
      if (activeFilter === 'app' && b.kind !== 'app') return false;
      if (activeFilter === 'form' && b.kind !== 'form') return false;
      if (activeFilter === 'manual' && b.scheduled) return false;
      if (activeFilter === 'scheduled' && !b.scheduled) return false;
      if (query) {
        var hay = (b.name + ' ' + (b.accountEmail || '') + ' ' + (b.server || '')).toLowerCase();
        if (hay.indexOf(query) < 0) return false;
      }
      return true;
    });

    var total = backupsSnapshot.total || 0;
    setChip('fb-backups-count', total > 0 ? total + ' · ' + size(backupsSnapshot.totalBytes || 0) : '', total > 0 ? 'good' : '');
    show('fb-backups-controls', total > 0);
    show('fb-backups-filters', total > 0);
    show('fb-backups-empty', total === 0);
    show('fb-backups-nomatch', total > 0 && filtered.length === 0);
    show('fb-backups-more', total > all.length);

    filtered.forEach(function (backup) { list.appendChild(renderBackup(backup)); });
    paint();
  }

  function renderBackups(answer) {
    backupsSnapshot = answer;
    renderBackupsList();

    show('fb-where-plugin', !answer.folder);
    show('fb-where-chosen', !!answer.folder);
    show('fb-use-own-folder', !!answer.folder);
    show('fb-folder-missing', !!(status && status.folderMissing));
    $('fb-folder').textContent = answer.folder || '';
    if (answer.folder) {
      setChip('fb-where-badge', status && status.folderMissing ? 'Folder missing' : 'Custom folder', status && status.folderMissing ? 'danger' : 'good');
    } else {
      setChip('fb-where-badge', 'Plugin folder', 'warn');
    }

    var schedNext = $('fb-sched-next');
    if (currentSettings.enabled && answer.nextScheduledAt) {
      schedNext.textContent = 'Next automatic run: ' + when(answer.nextScheduledAt) + ' (' + relativeTime(answer.nextScheduledAt) + '). Manual backups stay pinned until deleted.';
    } else {
      schedNext.textContent = 'Backups you start manually are pinned and stay until you delete them.';
    }

    var last = answer.lastRun;
    var lastBox = $('fb-last-run');
    lastBox.hidden = !last;
    if (last) {
      var hasIssue = !!(last.stopped || last.failedTotal);
      lastBox.className = 'fb-last-run' + (hasIssue ? ' is-warn' : '');
      $('fb-last-run-title').textContent = 'Last run: ' + (last.saved || 0) + (last.saved === 1 ? ' backup saved' : ' backups saved') + (last.failedTotal ? ', ' + last.failedTotal + ' failed' : '');
      $('fb-last-run-meta').textContent = when(last.at);
      var stoppedEl = $('fb-last-run-stopped');
      stoppedEl.hidden = !last.stopped;
      stoppedEl.textContent = last.stopped ? 'Stopped early: ' + last.stopped : '';

      var failList = $('fb-last-run-failures');
      failList.textContent = '';
      var failures = last.failed || [];
      failures.forEach(function (failure) {
        failList.appendChild(element('li', '', failure.name + ': ' + failure.reason));
      });
      var unsaid = (last.failedTotal || 0) - failures.length;
      if (unsaid > 0) {
        failList.appendChild(element('li', '', '…and ' + unsaid + ' more.'));
      }
      failList.hidden = failures.length === 0 && unsaid <= 0;
    }

    updateStats();
  }

  /** As many backups as the page is showing, a page at a time: an answer to OAIY has a limit. */
  function loadBackups() {
    var gathered = [];
    function next() {
      return call('backups.list', { offset: gathered.length, limit: Math.min(MOST_AT_ONCE, shown - gathered.length) }).then(function (answer) {
        gathered = gathered.concat(answer.backups || []);
        var more = gathered.length < shown && gathered.length < answer.total && (answer.backups || []).length > 0;
        return more ? next() : {
          backups: gathered,
          total: answer.total,
          totalBytes: answer.totalBytes || 0,
          lastRun: answer.lastRun,
          nextScheduledAt: answer.nextScheduledAt || null,
          folder: answer.folder,
        };
      });
    }
    return next();
  }

  function renderStatus(link) {
    currentLink = link;
    show('fb-no-windows', status.canAsk === false);
    show('fb-link-damaged', !!status.linkDamaged && !status.linked);
    show('fb-reach-error', !!status.reachError && status.linked);
    $('fb-reach-error-text').textContent = status.reachError || '';

    show('fb-connect', !status.linked);
    show('fb-linked', status.linked);
    var offer = !status.linked && link && link.pendingOffer ? link.pendingOffer : null;
    show('fb-pending-offer', !!offer);
    if (offer) {
      $('fb-offer-account').textContent = offer.accountEmail || '';
      $('fb-offer-server').textContent = offer.server || '';
    }
    if (status.linked) {
      $('fb-linked-server').textContent = link.server || '';
      $('fb-linked-account').textContent = link.accountEmail || '';
      $('fb-fingerprint').textContent = status.fingerprint || '';
    }
    var relink = status.state === 'needs-link' && status.linked;
    show('fb-relink', relink);
    show('fb-not-offered', status.state === 'not-offered');
    show('fb-approve', status.linked && !status.approved && !relink && status.state !== 'not-offered');

    if (status.approved) setChip('fb-link-badge', 'Approved', 'good');
    else if (relink) setChip('fb-link-badge', 'Reconnect', 'danger');
    else if (status.state === 'not-offered') setChip('fb-link-badge', 'Not enabled', 'warn');
    else if (status.linked) setChip('fb-link-badge', 'Pending approval', 'warn');
    else if (offer) setChip('fb-link-badge', 'Request waiting', 'warn');
    else setChip('fb-link-badge', '', '');

    if (status.hasKey && pendingSeed) {
      wipePendingSeedUi();
    }
    show('fb-key-none', !status.hasKey && !pendingSeed);
    show('fb-key-seed', !status.hasKey && !!pendingSeed);
    show('fb-key-set', status.hasKey);
    $('fb-key-id').textContent = status.keyId || '';
    if (status.hasKey) {
      setChip('fb-key-badge', 'Key ready', 'good');
    } else if (pendingSeed) {
      setChip('fb-key-badge', 'Save words', 'warn');
    } else {
      setChip('fb-key-badge', 'Not set up', 'warn');
    }
    $('fb-recover-summary').textContent = status.hasKey ? 'Switch to different twelve words' : 'I already have my words';

    // Clear stale sources when unlinked or no longer approved
    if (!status.approved && allSources.length > 0) {
      allSources = [];
      renderSourcesList();
    }

    paint();
  }

  function refresh() {
    if (refreshing) return Promise.resolve();
    refreshing = true;
    return call('status.get')
      .then(function (answer) {
        var wasApproved = !!(status && status.approved);
        var prevRunning = !!(status && status.running);
        status = answer;
        if (!busy && answer.running) {
          wasRunningInBackground = true;
        } else if (wasRunningInBackground && !answer.running && prevRunning) {
          wasRunningInBackground = false;
        }
        return call('link.get').then(function (link) {
          renderStatus(link);
          if (status.approved && !wasApproved) loadSources();
          return loadBackups();
        });
      })
      .then(renderBackups)
      .catch(function (error) {
        var raw = error && error.message ? error.message : String(error);
        say('bad', words(error), { offerPlugins: isNotRunningMessage(raw) });
      })
      .then(function () {
        refreshing = false;
      });
  }

  function loadSettings() {
    return call('settings.get').then(function (settings) {
      currentSettings = {
        enabled: !!settings.enabled,
        everyHours: Number(settings.everyHours) || 24,
        keep: Number(settings.keep) || 7,
      };
      $('fb-enabled').checked = currentSettings.enabled;
      $('fb-every').value = currentSettings.everyHours;
      $('fb-keep').value = currentSettings.keep;
      setChip('fb-sched-badge', currentSettings.enabled ? 'Active' : 'Off', currentSettings.enabled ? 'good' : '');
      paint();
    }).catch(function () {});
  }

  function updateWordCount() {
    var raw = ($('fb-words').value || '').trim();
    var count = raw ? raw.split(/\s+/).length : 0;
    var badge = $('fb-word-count');
    badge.textContent = count + ' / 12 words';
    badge.className = 'fb-word-count' + (count === 12 ? ' is-good' : count > 0 ? ' is-warn' : '');
  }

  /* ---- Clipboard helper (works inside OAIY's opaque-origin sandboxed iframe) ---- */

  function copyText(text) {
    if (!text) return Promise.resolve(false);
    // Try synchronous execCommand('copy') first while user gesture activation is active:
    // navigator.clipboard is blocked by Permissions-Policy inside OAIY's sandboxed iframe.
    var ta = document.createElement('textarea');
    ta.value = text;
    ta.setAttribute('readonly', '');
    ta.style.position = 'fixed';
    ta.style.top = '-9999px';
    ta.style.left = '-9999px';
    ta.style.opacity = '0';
    document.body.appendChild(ta);
    var copied = false;
    try {
      ta.focus();
      ta.select();
      if (typeof ta.setSelectionRange === 'function') {
        ta.setSelectionRange(0, text.length);
      }
      copied = !!(document.execCommand && document.execCommand('copy'));
    } catch (_) {
      copied = false;
    } finally {
      ta.value = '';
      if (ta.parentNode) ta.parentNode.removeChild(ta);
    }
    if (copied) return Promise.resolve(true);
    if (navigator.clipboard && typeof navigator.clipboard.writeText === 'function') {
      return navigator.clipboard.writeText(text).then(function () { return true; }, function () { return false; });
    }
    return Promise.resolve(false);
  }

  /* ---- Inline 12-word seed panel ---- */

  function renderPendingSeed() {
    var grid = $('fb-seed-grid');
    grid.textContent = '';
    grid.classList.toggle('is-masked', seedHidden);
    if (!pendingSeed) return;
    $('fb-seed-key-id').textContent = pendingSeed.keyId || '';
    $('fb-seed-toggle').textContent = seedHidden ? 'Show' : 'Hide';
    pendingSeed.words.forEach(function (word, idx) {
      var li = element('li', 'fb-seed-tile');
      li.appendChild(element('span', 'fb-seed-num', (idx + 1) + '.'));
      li.appendChild(element('span', 'fb-seed-word', seedHidden ? '••••••' : word));
      grid.appendChild(li);
    });
  }

  function wipePendingSeedUi() {
    pendingSeed = null;
    seedHidden = false;
    $('fb-seed-grid').textContent = '';
    $('fb-seed-key-id').textContent = '';
    $('fb-seed-saved').checked = false;
    show('fb-key-seed', false);
    if (status && !status.hasKey) show('fb-key-none', true);
    paint();
  }

  /* ---- In-UI confirmation modal ---- */

  function closeModal(confirmed) {
    var backdrop = $('fb-modal');
    if (backdrop.hidden) return;
    backdrop.hidden = true;
    var resolve = modalResolver;
    modalResolver = null;
    var target = modalReturnFocus;
    modalReturnFocus = null;
    if (target && typeof target.focus === 'function') {
      try { target.focus(); } catch (_) {}
    }
    if (resolve) resolve(!!confirmed);
  }

  function confirmDialog(opts) {
    if (modalResolver) closeModal(false);
    modalReturnFocus = document.activeElement;
    $('fb-modal-title').textContent = opts.title || 'Confirm';
    $('fb-modal-body').textContent = opts.body || '';

    var factsEl = $('fb-modal-facts');
    factsEl.textContent = '';
    if (opts.facts && opts.facts.length > 0) {
      opts.facts.forEach(function (item) {
        factsEl.appendChild(element('dt', '', item.label));
        factsEl.appendChild(element('dd', item.mono ? 'fb-mono' : '', item.value));
      });
      factsEl.hidden = false;
    } else {
      factsEl.hidden = true;
    }

    var listEl = $('fb-modal-list');
    listEl.textContent = '';
    if (opts.list && opts.list.length > 0) {
      opts.list.forEach(function (line) {
        listEl.appendChild(element('li', '', line));
      });
      listEl.hidden = false;
    } else {
      listEl.hidden = true;
    }

    var warnEl = $('fb-modal-warn');
    warnEl.textContent = opts.warning || '';
    warnEl.hidden = !opts.warning;

    var checkRow = $('fb-modal-check-row');
    var checkInput = $('fb-modal-check');
    checkInput.checked = false;
    if (opts.requireCheck) {
      $('fb-modal-check-label').textContent = opts.requireCheck;
      checkRow.hidden = false;
    } else {
      checkRow.hidden = true;
    }

    var confirmBtn = $('fb-modal-confirm');
    confirmBtn.textContent = opts.confirmLabel || 'Confirm';
    confirmBtn.className = 'fb-button ' + (opts.danger ? 'is-danger-solid' : 'is-primary');
    confirmBtn.disabled = !!opts.requireCheck;
    $('fb-modal-cancel').textContent = opts.cancelLabel || 'Cancel';

    $('fb-modal').hidden = false;
    (opts.danger ? $('fb-modal-cancel') : confirmBtn).focus();

    return new Promise(function (resolve) {
      modalResolver = resolve;
    });
  }

  $('fb-modal-check').addEventListener('change', function () {
    $('fb-modal-confirm').disabled = !$('fb-modal-check').checked;
  });
  $('fb-modal-cancel').addEventListener('click', function () { closeModal(false); });
  $('fb-modal-close').addEventListener('click', function () { closeModal(false); });
  $('fb-modal-confirm').addEventListener('click', function () {
    if (!$('fb-modal-confirm').disabled) closeModal(true);
  });
  $('fb-modal').addEventListener('click', function (event) {
    if (event.target === $('fb-modal')) closeModal(false);
  });
  document.addEventListener('keydown', function (event) {
    if (event.key === 'Escape' && !$('fb-modal').hidden) {
      event.preventDefault();
      closeModal(false);
    }
  });

  /* ---- Event bindings ---- */

  $('fb-said-close').addEventListener('click', function () { say('', ''); });

  $('fb-open-plugins').addEventListener('click', function () {
    if (typeof HOST.navigate === 'function') {
      HOST.navigate('plugins').catch(function () {});
    }
  });

  $('fb-copy-fp').addEventListener('click', function () {
    var fp = ($('fb-fingerprint').textContent || '').trim();
    if (!fp) return;
    copyText(fp).then(function (ok) {
      if (ok) {
        var btn = $('fb-copy-fp');
        btn.textContent = 'Copied';
        hostToast('success', 'Fingerprint copied to clipboard.');
        setTimeout(function () { btn.textContent = 'Copy'; }, 1800);
      } else {
        selectFingerprint();
      }
    });
  });

  function selectFingerprint() {
    var el = $('fb-fingerprint');
    if (window.getSelection && document.createRange) {
      var range = document.createRange();
      range.selectNodeContents(el);
      var sel = window.getSelection();
      sel.removeAllRanges();
      sel.addRange(range);
      say('', 'Fingerprint selected — press Ctrl+C (or Cmd+C) to copy.');
    }
  }

  $('fb-offer-accept').addEventListener('click', function () {
    var offer = currentLink && currentLink.pendingOffer;
    if (!offer || !offer.id) return;
    act('link.offer', { action: 'accept', offerId: offer.id }, 'Connecting to ' + offer.server + '…', function (result) {
      return 'Connected to ' + result.server + '. Now approve this computer in FormLogic.';
    });
  });

  $('fb-offer-decline').addEventListener('click', function () {
    var offer = currentLink && currentLink.pendingOffer;
    if (!offer || !offer.id) return;
    act('link.offer', { action: 'decline', offerId: offer.id }, 'Declining connection request…', 'Connection request declined.');
  });

  $('fb-connect').addEventListener('submit', function (event) {
    event.preventDefault();
    var server = ($('fb-server').value || '').trim();
    if (!server) {
      say('bad', 'Enter your FormLogic address first (for example https://your-formlogic.example).');
      $('fb-server').focus();
      return;
    }
    act('link.connect', { server: server }, 'Waiting for you to sign in in your browser…', function (result) {
      $('fb-server').value = '';
      return 'Connected to ' + result.server + '. Now approve this computer in FormLogic.';
    });
  });

  $('fb-forget').addEventListener('click', function () {
    var srv = (currentLink && currentLink.server) || '';
    var acct = (currentLink && currentLink.accountEmail) || '';
    confirmDialog({
      title: 'Forget FormLogic link?',
      body: 'This computer will stop taking backups from this account. Any backups already stored here will remain untouched.',
      facts: [
        { label: 'Server', value: srv, mono: true },
        { label: 'Account', value: acct },
      ],
      confirmLabel: 'Forget link',
      danger: true,
    }).then(function (ok) {
      if (!ok) return;
      act('link.forget', {}, 'Forgetting FormLogic link…', function (result) {
        allSources = [];
        renderSourcesList();
        return result.endedAtServer
          ? 'Link forgotten.'
          : 'Forgotten here, but FormLogic could not be reached. Revoke this computer in FormLogic under Settings → Linked Desktops → Data nodes.';
      });
    });
  });

  $('fb-setup').addEventListener('click', function () {
    if (busy) return;
    busy = true;
    paint();
    say('', 'Generating twelve recovery words…', { spinning: true });
    call('key.setup', { action: 'begin' })
      .then(function (started) { return finished(started); })
      .then(function (result) {
        var list = String((result && result.words) || '').trim().split(/\s+/).filter(Boolean);
        if (list.length !== 12 || !result.setupId) {
          throw new Error('Could not generate twelve recovery words. Try again.');
        }
        pendingSeed = { setupId: result.setupId, keyId: result.keyId || '', words: list };
        seedHidden = false;
        $('fb-seed-saved').checked = false;
        renderPendingSeed();
        show('fb-key-none', false);
        show('fb-key-seed', true);
        setChip('fb-key-badge', 'Save words', 'warn');
        say('', 'Copy or write down all twelve words below, then activate your backup key.');
      })
      .catch(function (error) {
        var raw = error && error.message ? error.message : String(error);
        say('bad', words(error), { offerPlugins: isNotRunningMessage(raw) });
        hostToast('error', words(error));
      })
      .then(function () {
        busy = false;
        paint();
        if (pendingSeed) {
          try { $('fb-seed-copy').focus(); } catch (_) {}
        }
      });
  });

  $('fb-seed-copy').addEventListener('click', function () {
    if (!pendingSeed || !pendingSeed.words.length) return;
    copyText(pendingSeed.words.join(' ')).then(function (ok) {
      if (ok) {
        var label = $('fb-seed-copy-label');
        label.textContent = 'Copied!';
        hostToast('success', 'Twelve recovery words copied to clipboard.');
        say('good', 'Twelve recovery words copied to clipboard. Store them safely, then check the box to activate.');
        setTimeout(function () { label.textContent = 'Copy seed'; }, 2200);
      } else {
        say('bad', 'Could not access the clipboard automatically. Write the twelve words down in order.');
      }
    });
  });

  $('fb-seed-toggle').addEventListener('click', function () {
    seedHidden = !seedHidden;
    renderPendingSeed();
  });

  $('fb-seed-saved').addEventListener('change', paint);

  $('fb-seed-confirm').addEventListener('click', function () {
    if (!pendingSeed || !$('fb-seed-saved').checked) return;
    var setupId = pendingSeed.setupId;
    act('key.setup', { action: 'confirm', setupId: setupId }, 'Activating your backup key…', function () {
      wipePendingSeedUi();
      return 'Your backup key is ready.';
    });
  });

  $('fb-seed-cancel').addEventListener('click', function () {
    var setupId = pendingSeed ? pendingSeed.setupId : null;
    wipePendingSeedUi();
    say('', 'Setup cancelled — no backup key was saved.');
    if (setupId) {
      call('key.setup', { action: 'cancel', setupId: setupId }).catch(function () {});
    }
  });

  $('fb-words').addEventListener('input', updateWordCount);

  $('fb-recover-form').addEventListener('submit', function (event) {
    event.preventDefault();
    var typed = $('fb-words');
    var list = typed.value.trim().toLowerCase().split(/\s+/).filter(Boolean);
    if (list.length !== 12) {
      say('bad', 'Enter all twelve recovery words separated by spaces (currently ' + list.length + ').');
      typed.focus();
      return;
    }
    var given = list.join(' ');
    var runRecover = function () {
      typed.value = '';
      updateWordCount();
      act('key.recover', { words: given }, 'Deriving and verifying your backup key…', 'Your backup key is ready.').then(function () {
        if (status && status.hasKey) {
          $('fb-recover').open = false;
        }
      });
    };
    if (status && status.hasKey) {
      confirmDialog({
        title: 'Replace backup key on this computer?',
        body: 'New backups will be sealed to the key derived from these twelve words. Existing backups already on this computer stay as they are.',
        facts: status.keyId ? [{ label: 'Current key', value: status.keyId, mono: true }] : [],
        confirmLabel: 'Replace key',
      }).then(function (ok) {
        if (ok) runRecover();
      });
    } else {
      runRecover();
    }
  });

  function runAllBackups() {
    act('backup.run', {}, 'Backing up all apps and forms…', ranWords);
  }
  $('fb-run-all').addEventListener('click', runAllBackups);
  $('fb-hero-run').addEventListener('click', runAllBackups);

  $('fb-sources-refresh').addEventListener('click', loadSources);
  $('fb-sources-filter').addEventListener('input', renderSourcesList);

  $('fb-backups-search').addEventListener('input', renderBackupsList);
  Array.prototype.forEach.call(document.querySelectorAll('#fb-backups-filters .fb-filter-chip'), function (chip) {
    chip.addEventListener('click', function () {
      activeFilter = chip.dataset.filter || 'all';
      Array.prototype.forEach.call(document.querySelectorAll('#fb-backups-filters .fb-filter-chip'), function (c) {
        c.classList.toggle('is-active', c === chip);
      });
      renderBackupsList();
    });
  });

  $('fb-choose-folder').addEventListener('click', function () {
    act('backups.move', { to: 'chosen' }, 'Choose a folder in the folder picker.', function (res) {
      var n = res && typeof res.moved === 'number' ? res.moved : 0;
      return n > 0 ? 'Moved backups to the new folder.' : 'Backup folder updated.';
    });
  });

  $('fb-use-own-folder').addEventListener('click', function () {
    confirmDialog({
      title: 'Move backups back into the plugin folder?',
      body: 'All backups will be moved into OAIY\'s internal plugin-data folder.',
      warning: 'Uninstalling FormLogic Backups deletes everything inside the plugin folder, and OAIY\'s own backup skips it.',
      confirmLabel: 'Move to plugin folder',
      danger: true,
    }).then(function (ok) {
      if (!ok) return;
      act('backups.move', { to: 'plugin' }, 'Moving backups into the plugin folder…', 'Backups moved back into the plugin folder.');
    });
  });

  $('fb-backups-more').addEventListener('click', function () {
    shown += PAGE;
    refresh();
  });

  ['fb-enabled', 'fb-every', 'fb-keep'].forEach(function (id) {
    $(id).addEventListener('input', paint);
    $(id).addEventListener('change', paint);
  });

  $('fb-schedule').addEventListener('submit', function (event) {
    event.preventDefault();
    var every = Math.min(720, Math.max(1, Math.round(Number($('fb-every').value) || 24)));
    var keep = Math.min(365, Math.max(1, Math.round(Number($('fb-keep').value) || 7)));
    $('fb-every').value = every;
    $('fb-keep').value = keep;
    act('settings.set', {
      enabled: $('fb-enabled').checked,
      everyHours: every,
      keep: keep,
    }, 'Saving backup schedule…', 'Backup schedule saved.').then(loadSettings);
  });

  updateWordCount();
  refresh();
  loadSettings();
  setInterval(function () { if (!busy && !document.hidden) refresh(); }, 5000);
})();
