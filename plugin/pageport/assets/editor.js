(function () {
  var cfg = window.PagePortEdit;
  if (!cfg) return;

  var changes = {};
  var currentLink = null;

  var style = document.createElement('style');
  style.textContent =
    '[data-pp^="t"]{outline:1px dashed transparent;outline-offset:2px;cursor:text;transition:outline-color .15s}' +
    '[data-pp^="t"]:hover{outline-color:#2271b1}' +
    '[data-pp^="t"]:focus{outline:2px solid #2271b1}' +
    'img[data-pp]{cursor:pointer}' +
    'img[data-pp]:hover{outline:3px solid #2271b1;outline-offset:-3px}' +
    'img[data-pp].pp-busy{opacity:.4!important}' +
    '#pp-bar{position:fixed;left:50%;bottom:16px;transform:translateX(-50%);z-index:2147483647;display:flex;gap:10px;align-items:center;' +
    'background:#1d2327;color:#fff;padding:10px 14px;border-radius:10px;box-shadow:0 8px 30px rgba(0,0,0,.35);' +
    'font:14px/1.3 -apple-system,BlinkMacSystemFont,"Segoe UI",sans-serif;max-width:calc(100vw - 24px)}' +
    '#pp-bar span{opacity:.85;white-space:nowrap;overflow:hidden;text-overflow:ellipsis}' +
    '#pp-bar button{font:inherit;border:0;border-radius:6px;padding:8px 14px;cursor:pointer;background:#3c434a;color:#fff;white-space:nowrap}' +
    '#pp-bar button:disabled{opacity:.4;cursor:default}' +
    '#pp-bar button.pp-primary{background:#2271b1}';
  document.head.appendChild(style);

  var bar = document.createElement('div');
  bar.id = 'pp-bar';
  bar.innerHTML =
    '<span id="pp-msg">Haz clic en un texto o una imagen para cambiarlo.</span>' +
    '<button type="button" id="pp-link" disabled>Cambiar enlace</button>' +
    '<button type="button" id="pp-save" class="pp-primary" disabled>Guardar</button>' +
    '<button type="button" id="pp-exit">Salir</button>';
  document.body.appendChild(bar);

  var msg = bar.querySelector('#pp-msg');
  var linkBtn = bar.querySelector('#pp-link');
  var saveBtn = bar.querySelector('#pp-save');
  var picker = document.createElement('input');
  picker.type = 'file';
  picker.accept = 'image/*';
  picker.hidden = true;
  document.body.appendChild(picker);

  function say(text) {
    msg.textContent = text;
  }

  function pending() {
    return Object.keys(changes).length;
  }

  function set(id, value) {
    changes[id] = value;
    saveBtn.disabled = false;
    say(pending() + (pending() === 1 ? ' cambio sin guardar.' : ' cambios sin guardar.'));
  }

  // Pages often hide elements until a script reveals them on scroll. Scripts are off here, so show everything.
  function unhide() {
    document.querySelectorAll('body *').forEach(function (el) {
      if (bar.contains(el)) return;
      if (parseFloat(getComputedStyle(el).opacity) < 0.1) {
        el.style.setProperty('opacity', '1', 'important');
        el.style.setProperty('transform', 'none', 'important');
      }
    });
  }
  unhide();
  window.addEventListener('load', unhide);

  document.querySelectorAll('[data-pp^="t"]').forEach(function (el) {
    el.setAttribute('contenteditable', 'plaintext-only');
    if (el.contentEditable !== 'plaintext-only') el.setAttribute('contenteditable', 'true');
    el.spellcheck = false;
    el.addEventListener('input', function () {
      set(el.getAttribute('data-pp'), el.textContent);
    });
    el.addEventListener('keydown', function (e) {
      if (e.key === 'Enter') {
        e.preventDefault();
        el.blur();
      }
    });
    el.addEventListener('paste', function (e) {
      e.preventDefault();
      var text = (e.clipboardData || window.clipboardData).getData('text').replace(/\s+/g, ' ');
      document.execCommand('insertText', false, text);
    });
  });

  document.addEventListener(
    'click',
    function (e) {
      if (bar.contains(e.target)) return;
      var img = e.target.closest('img[data-pp]');
      if (e.target.closest('a, button, label, summary') || img) e.preventDefault();
      if (img && cfg.upload) {
        picker.onchange = function () {
          if (picker.files[0]) upload(img, picker.files[0]);
          picker.value = '';
        };
        picker.click();
      }
    },
    true
  );
  document.addEventListener('submit', function (e) { e.preventDefault(); }, true);

  document.addEventListener('focusin', function (e) {
    if (bar.contains(e.target)) return;
    currentLink = e.target.closest('a[data-pp-link]');
    linkBtn.disabled = !currentLink;
  });

  linkBtn.addEventListener('click', function () {
    if (!currentLink) return;
    var value = window.prompt('Dirección del enlace:', currentLink.getAttribute('href'));
    if (value === null || value.trim() === '') return;
    currentLink.setAttribute('href', value.trim());
    set(currentLink.getAttribute('data-pp-link'), value.trim());
  });

  function post(action, fill) {
    var data = new FormData();
    data.append('action', action);
    data.append('post', cfg.post);
    data.append('nonce', cfg.nonce);
    fill(data);
    return fetch(cfg.ajax, { method: 'POST', credentials: 'same-origin', body: data })
      .then(function (r) { return r.json(); })
      .then(function (json) {
        if (!json || !json.success) throw new Error((json && json.data) || 'Error');
        return json.data;
      });
  }

  function upload(img, file) {
    img.classList.add('pp-busy');
    say('Subiendo imagen...');
    post('pageport_upload', function (data) { data.append('file', file); })
      .then(function (res) {
        img.removeAttribute('srcset');
        img.removeAttribute('sizes');
        img.src = res.url;
        set(img.getAttribute('data-pp'), res.url);
      })
      .catch(function (err) { say('No se pudo subir: ' + err.message); })
      .then(function () { img.classList.remove('pp-busy'); });
  }

  saveBtn.addEventListener('click', function () {
    saveBtn.disabled = true;
    say('Guardando...');
    post('pageport_save', function (data) {
      data.append('hash', cfg.hash);
      data.append('changes', JSON.stringify(changes));
    })
      .then(function (res) {
        cfg.hash = res.hash;
        changes = {};
        say('Guardado.');
      })
      .catch(function (err) {
        saveBtn.disabled = false;
        say('No se pudo guardar: ' + err.message);
      });
  });

  bar.querySelector('#pp-exit').addEventListener('click', function () {
    window.location.href = cfg.exit;
  });

  window.addEventListener('beforeunload', function (e) {
    if (pending()) {
      e.preventDefault();
      e.returnValue = '';
    }
  });
})();
