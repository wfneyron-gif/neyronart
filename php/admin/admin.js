(function () {
  'use strict';

  document.addEventListener('submit', function (e) {
    var msg = e.target.getAttribute && e.target.getAttribute('data-confirm');
    if (msg && !window.confirm(msg)) e.preventDefault();
  });

  // Превью через data: URL: CSP разрешает img-src только 'self' и data:, blob: запрещён.
  document.addEventListener('change', function (e) {
    var input = e.target;
    if (!input.matches || !input.matches('input[type="file"][data-preview]')) return;
    var file = input.files && input.files[0];
    var box = input.parentNode.querySelector('[data-preview-box]');
    if (!file || !box) return;
    var max = parseInt(input.getAttribute('data-max'), 10) || 0;
    if (max && file.size > max) {
      window.alert('Файл больше 8 МБ. Выберите изображение поменьше.');
      input.value = '';
      return;
    }
    var reader = new FileReader();
    reader.onload = function () {
      var img = box.querySelector('[data-preview-img]');
      var empty = box.querySelector('[data-preview-empty]');
      if (empty) empty.hidden = true;
      img.hidden = false;
      img.src = reader.result;
    };
    reader.readAsDataURL(file);
  });

  var list = document.querySelector('[data-comps]');
  if (!list) return;

  function renumber() {
    var items = list.querySelectorAll('[data-comp]');
    for (var i = 0; i < items.length; i++) {
      items[i].querySelector('[data-comp-num]').textContent = 'Блок ' + (i + 1);
    }
  }

  document.addEventListener('click', function (e) {
    var add = e.target.closest('[data-comp-add]');
    if (add) {
      var tpl = document.getElementById('comp-tpl');
      list.appendChild(document.importNode(tpl.content, true));
      renumber();
      var inputs = list.querySelectorAll('[data-comp]:last-child input');
      if (inputs[0]) inputs[0].focus();
      return;
    }
    var btn = e.target.closest('[data-comp-act]');
    if (!btn) return;
    var item = btn.closest('[data-comp]');
    var act = btn.getAttribute('data-comp-act');
    if (act === 'del') item.remove();
    else if (act === 'up' && item.previousElementSibling) list.insertBefore(item, item.previousElementSibling);
    else if (act === 'down' && item.nextElementSibling) list.insertBefore(item.nextElementSibling, item);
    renumber();
  });

  renumber();
})();
