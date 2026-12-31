(function () {
  'use strict';
  var $ = function (id) { return document.getElementById(id); };
  var all = function (sel) { return Array.prototype.slice.call(document.querySelectorAll(sel)); };
  var mode = 'url';
  var fields = {
    url: ['Website URL', 'https://example.com'],
    sitemap: ['Sitemap URL', 'https://example.com/sitemap.xml'],
    list: ['Paste URLs (comma or space separated)', 'https://example.com/pricing, https://example.com/docs']
  };
  var generated = false;

  function press(group, btn) {
    group.forEach(function (b) { b.setAttribute('aria-pressed', String(b === btn)); });
  }
  function showError(el, msg) { el.textContent = msg; el.hidden = !msg; }

  function api(payload) {
    return fetch('/api.php', {
      method: 'POST',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify(payload)
    }).then(function (res) {
      return res.json().catch(function () { throw new Error('The server did not respond properly. Please try again.'); })
        .then(function (data) {
          if (!res.ok || data.error) throw new Error(data.error || 'Something went wrong.');
          return data;
        });
    });
  }

  function busy(btn, label) {
    var old = btn.textContent;
    btn.disabled = true;
    btn.textContent = label;
    return function () { btn.disabled = false; btn.textContent = old; };
  }

  if ($('gen')) {
  all('.pill').forEach(function (btn) {
    btn.addEventListener('click', function () {
      mode = btn.dataset.mode;
      press(all('.pill'), btn);
      $('fieldLabel').textContent = fields[mode][0];
      $('url').placeholder = fields[mode][1];
      $('url').value = '';
      showError($('error'), '');
    });
  });

  function generate() {
    var value = $('url').value.trim();
    if (!value) { showError($('error'), 'Please enter an address first.'); return; }
    if ($('gen').disabled) return;
    showError($('error'), '');
    var done = busy($('gen'), 'Reading pages…');
    $('status').textContent = 'generating, this can take up to a minute';
    api({ action: 'generate', mode: mode, value: value, docs: $('docs').checked, blog: $('blog').checked, legal: $('legal').checked })
      .then(function (data) {
        $('output').textContent = data.text;
        generated = true;
        $('status').textContent = data.pages + ' pages' + (data.weak ? ', ' + data.weak + ' need a better description' : '');
        $('output').scrollIntoView({ block: 'nearest' });
      })
      .catch(function (e) { $('status').textContent = generated ? 'previous result' : 'example'; showError($('error'), e.message); })
      .then(done);
  }
  $('gen').addEventListener('click', generate);
  $('url').addEventListener('keydown', function (e) { if (e.key === 'Enter') generate(); });

  $('copy').addEventListener('click', function () {
    navigator.clipboard.writeText($('output').textContent).then(function () {
      $('copy').textContent = 'Copied';
      setTimeout(function () { $('copy').textContent = 'Copy'; }, 1500);
    });
  });

  $('download').addEventListener('click', function () {
    var link = document.createElement('a');
    link.href = URL.createObjectURL(new Blob([$('output').textContent], { type: 'text/plain;charset=utf-8' }));
    link.download = 'llms.txt';
    document.body.appendChild(link);
    link.click();
    link.remove();
    setTimeout(function () { URL.revokeObjectURL(link.href); }, 1000);
  });

  }

  if ($('check')) {
  var labels = { pass: ['Pass', '#136C43'], warn: ['Warning', '#8A5300'], fail: ['Fail', '#A31D1D'] };
  function check() {
    var value = $('vurl').value.trim();
    if (!value) { showError($('verr'), 'Please enter your llms.txt URL.'); return; }
    if ($('check').disabled) return;
    showError($('verr'), '');
    $('results').textContent = '';
    var done = busy($('check'), 'Checking…');
    api({ action: 'validate', value: value })
      .then(function (data) {
        data.checks.forEach(function (c) {
          var li = document.createElement('li');
          var tag = document.createElement('strong');
          tag.textContent = labels[c.level][0];
          tag.style.color = labels[c.level][1];
          li.appendChild(tag);
          li.appendChild(document.createTextNode(' · ' + c.msg));
          $('results').appendChild(li);
        });
      })
      .catch(function (e) { showError($('verr'), e.message); })
      .then(done);
  }
  $('check').addEventListener('click', check);
  $('vurl').addEventListener('keydown', function (e) { if (e.key === 'Enter') check(); });

  }

  function block(bots) {
    return bots.map(function (b) { return 'User-agent: ' + b + '\nDisallow: /\n'; }).join('\n') + '\nUser-agent: *\nAllow: /\n';
  }
  var train = ['GPTBot', 'ClaudeBot', 'Google-Extended', 'CCBot'];
  var robots = [
    'User-agent: *\nAllow: /\n',
    block(train),
    block(train.concat(['OAI-SearchBot', 'ChatGPT-User', 'Claude-SearchBot', 'Claude-User', 'PerplexityBot']))
  ];
  all('.rule').forEach(function (btn) {
    btn.addEventListener('click', function () {
      press(all('.rule'), btn);
      $('robotsText').textContent = robots[Number(btn.dataset.rule)];
    });
  });
})();

/* tool pages: llms-full generator, validator, robots.txt tester, discovery checker */
(function () {
  'use strict';
  var box = document.querySelector('[data-tool]');
  if (!box) return;
  var tool = box.dataset.tool;
  var q = function (s) { return box.querySelector(s); };
  var input = q('#toolurl'), button = q('[data-run]'), error = q('[role=alert]'), results = q('ul'), output = q('pre');
  var status = q('[role=status]'), content = q('[data-content]'), file = q('[data-file]'), reportRow = q('[data-reportrow]');
  var colors = { pass: '#136C43', warn: '#8A5300', fail: '#A31D1D' };
  var names = { pass: 'Pass', warn: 'Warning', fail: 'Fail' };
  var report = '';

  function show(msg) { error.textContent = msg; error.hidden = !msg; }
  function save(text, name) {
    var link = document.createElement('a');
    link.href = URL.createObjectURL(new Blob([text], { type: 'text/plain;charset=utf-8' }));
    link.download = name;
    document.body.appendChild(link);
    link.click();
    link.remove();
    setTimeout(function () { URL.revokeObjectURL(link.href); }, 1000);
  }
  if (file) file.addEventListener('change', function () {
    var f = file.files[0];
    if (!f) return;
    if (f.size > 200000) { show('That file is too large (limit 200 KB).'); return; }
    f.text().then(function (t) { content.value = t; show(''); });
  });
  function run() {
    var value = input.value.trim();
    var pasted = content ? content.value.trim() : '';
    if (!value && !(tool === 'validate' && pasted)) { show('Please enter an address first.'); return; }
    if (button.disabled) return;
    show('');
    var old = button.textContent;
    button.disabled = true;
    button.textContent = 'Working…';
    if (results) { results.textContent = ''; status.hidden = true; reportRow.hidden = true; }
    var payload = tool === 'full'
      ? { action: 'generate', mode: 'url', full: true, value: value, docs: true, blog: true, legal: false, max: Number(q('[data-max]').value) }
      : { action: tool, value: value };
    if (pasted) payload.content = content.value;
    var bot = q('[data-bot]');
    if (bot && bot.value) payload.bot = bot.value;
    fetch('/api.php', { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify(payload) })
      .then(function (res) {
        return res.json().catch(function () { throw new Error('The server did not respond properly. Please try again.'); })
          .then(function (data) { if (!res.ok || data.error) throw new Error(data.error || 'Something went wrong.'); return data; });
      })
      .then(function (data) {
        if (tool === 'full') {
          output.textContent = data.text;
          output.parentNode.hidden = false;
          status.textContent = data.pages + ' pages' + (data.weak ? ', ' + data.weak + ' had very little text' : '');
          return;
        }
        report = (pasted && tool === 'validate' ? 'Pasted text' : value) + '\n';
        var score = 100;
        data.checks.forEach(function (c) {
          var li = document.createElement('li'), tag = document.createElement('strong');
          tag.textContent = c.label || names[c.level];
          tag.style.color = colors[c.level];
          li.appendChild(tag);
          li.appendChild(document.createTextNode(' · ' + c.msg));
          results.appendChild(li);
          report += '\n' + tag.textContent + ' - ' + c.msg;
          score -= c.level === 'fail' ? 20 : c.level === 'warn' ? 7 : 0;
        });
        if (tool === 'validate') {
          score = Math.max(0, score);
          status.textContent = 'Score: ' + score + '/100';
          status.hidden = false;
          report += '\n\nScore: ' + score + '/100';
        }
        reportRow.hidden = false;
      })
      .catch(function (e) { show(e.message); })
      .then(function () { button.disabled = false; button.textContent = old; });
  }
  button.addEventListener('click', run);
  input.addEventListener('keydown', function (e) { if (e.key === 'Enter') run(); });

  var copy = q('[data-copy]'), dl = q('[data-save]'), rep = q('[data-report]');
  if (copy) copy.addEventListener('click', function () {
    navigator.clipboard.writeText(output.textContent).then(function () {
      copy.textContent = 'Copied';
      setTimeout(function () { copy.textContent = 'Copy'; }, 1500);
    });
  });
  if (dl) dl.addEventListener('click', function () { save(output.textContent, 'llms-full.txt'); });
  if (rep) rep.addEventListener('click', function () { save(report + '\n', 'llms-report.txt'); });
})();

/* robots.txt builder */
(function () {
  'use strict';
  var box = document.querySelector('[data-robots]');
  if (!box) return;
  var q = function (s) { return box.querySelector(s); };
  var selects = Array.prototype.slice.call(box.querySelectorAll('[data-ua]'));
  var output = q('pre');
  function lines(el) { return el.value.split(/\r?\n/).map(function (x) { return x.trim(); }).filter(Boolean); }
  function build() {
    var delay = q('[data-delay]').value;
    var paths = lines(q('[data-paths]')).map(function (p) { return p.charAt(0) === '/' || p.charAt(0) === '*' ? p : '/' + p; });
    var blockAll = q('[data-default]').value === 'Disallow';
    var out = [];
    selects.forEach(function (s) {
      if (!s.value) return;
      out.push('User-agent: ' + s.dataset.ua);
      if (s.value === 'Disallow') out.push('Disallow: /');
      else {
        // a named group replaces the * group, so blocked paths are repeated
        paths.forEach(function (p) { out.push('Disallow: ' + p); });
        out.push('Allow: /');
      }
      out.push('');
    });
    out.push('User-agent: *');
    if (blockAll) out.push('Disallow: /');
    else if (paths.length) paths.forEach(function (p) { out.push('Disallow: ' + p); });
    else out.push('Allow: /');
    if (delay) out.push('Crawl-delay: ' + delay);
    var maps = lines(q('[data-maps]'));
    if (maps.length) { out.push(''); maps.forEach(function (m) { out.push('Sitemap: ' + m); }); }
    output.textContent = out.join('\n') + '\n';
  }
  var ai = ['AI search', 'AI assistants opening a page for a user'];
  Array.prototype.forEach.call(box.querySelectorAll('[data-preset]'), function (b) {
    b.addEventListener('click', function () {
      var p = b.dataset.preset;
      selects.forEach(function (s) {
        var g = s.dataset.group;
        s.value = (p !== 'open' && g === 'AI training') || (p === 'ai' && ai.indexOf(g) !== -1) ? 'Disallow' : '';
      });
      build();
    });
  });
  box.addEventListener('input', build);
  box.addEventListener('change', build);
  q('[data-copy]').addEventListener('click', function () {
    var b = this;
    navigator.clipboard.writeText(output.textContent).then(function () {
      b.textContent = 'Copied';
      setTimeout(function () { b.textContent = 'Copy'; }, 1500);
    });
  });
  q('[data-save]').addEventListener('click', function () {
    var link = document.createElement('a');
    link.href = URL.createObjectURL(new Blob([output.textContent], { type: 'text/plain' }));
    link.download = 'robots.txt';
    document.body.appendChild(link);
    link.click();
    link.remove();
  });
  build();
})();

/* header menus: one open at a time */
(function () {
  'use strict';
  var menus = Array.prototype.slice.call(document.querySelectorAll('.dd'));
  document.addEventListener('click', function (e) { menus.forEach(function (m) { if (!m.contains(e.target)) m.open = false; }); });
  document.addEventListener('keydown', function (e) { if (e.key === 'Escape') menus.forEach(function (m) { m.open = false; }); });
})();

/* "on this page": highlight the section being read */
(function () {
  'use strict';
  var links = Array.prototype.slice.call(document.querySelectorAll('.toc a'));
  if (!links.length) return;
  var heads = links.map(function (a) { return document.getElementById(a.hash.slice(1)); });
  var queued = false;
  function mark() {
    queued = false;
    var current = 0;
    heads.forEach(function (h, i) { if (h.getBoundingClientRect().top <= 120) current = i; });
    if (window.innerHeight + window.scrollY >= document.documentElement.scrollHeight - 4) current = heads.length - 1;
    links.forEach(function (a, i) { a.classList.toggle('on', i === current); });
  }
  window.addEventListener('scroll', function () { if (!queued) { queued = true; requestAnimationFrame(mark); } }, { passive: true });
  mark();
})();
