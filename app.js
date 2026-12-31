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

/* extra tools: llms-full generator, robots.txt tester, discovery checker */
(function () {
  'use strict';
  var box = document.querySelector('[data-tool]');
  if (!box) return;
  var tool = box.dataset.tool;
  var input = box.querySelector('input'), button = box.querySelector('[data-run]');
  var error = box.querySelector('[role=alert]'), results = box.querySelector('ul'), output = box.querySelector('pre');
  var status = box.querySelector('[role=status]');
  var colors = { pass: '#136C43', warn: '#8A5300', fail: '#A31D1D' };
  var names = { pass: 'Pass', warn: 'Warning', fail: 'Fail' };

  function show(msg) { error.textContent = msg; error.hidden = !msg; }
  function run() {
    var value = input.value.trim();
    if (!value) { show('Please enter an address first.'); return; }
    if (button.disabled) return;
    show('');
    var old = button.textContent;
    button.disabled = true;
    button.textContent = 'Working…';
    if (results) results.textContent = '';
    var payload = tool === 'full'
      ? { action: 'generate', mode: 'url', full: true, value: value, docs: true, blog: true, legal: false }
      : { action: tool, value: value };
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
        data.checks.forEach(function (c) {
          var li = document.createElement('li'), tag = document.createElement('strong');
          tag.textContent = c.label || names[c.level];
          tag.style.color = colors[c.level];
          li.appendChild(tag);
          li.appendChild(document.createTextNode(' · ' + c.msg));
          results.appendChild(li);
        });
      })
      .catch(function (e) { show(e.message); })
      .then(function () { button.disabled = false; button.textContent = old; });
  }
  button.addEventListener('click', run);
  input.addEventListener('keydown', function (e) { if (e.key === 'Enter') run(); });

  var copy = box.querySelector('[data-copy]'), save = box.querySelector('[data-save]');
  if (copy) copy.addEventListener('click', function () {
    navigator.clipboard.writeText(output.textContent).then(function () {
      copy.textContent = 'Copied';
      setTimeout(function () { copy.textContent = 'Copy'; }, 1500);
    });
  });
  if (save) save.addEventListener('click', function () {
    var link = document.createElement('a');
    link.href = URL.createObjectURL(new Blob([output.textContent], { type: 'text/plain;charset=utf-8' }));
    link.download = 'llms-full.txt';
    document.body.appendChild(link);
    link.click();
    link.remove();
    setTimeout(function () { URL.revokeObjectURL(link.href); }, 1000);
  });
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
