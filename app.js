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
  var labels = { pass: ['Pass', '#14532D'], warn: ['Warning', '#8A5300'], fail: ['Fail', '#A31D1D'] };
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
