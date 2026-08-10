(function () {
  function getQueryParam(name) {
    var match = new RegExp('[?&]' + name + '=([^&]*)').exec(window.location.search);
    return match ? decodeURIComponent(match[1].replace(/\+/g, ' ')) : '';
  }

  function notifyApp(payload) {
    try {
      if (typeof uni !== 'undefined' && uni.postMessage) {
        uni.postMessage({ data: payload });
        return true;
      }
    } catch (e) {}
    return false;
  }

  window.openPayResultKefu = function () {
    var kefu = getQueryParam('kefu');
    if (!kefu) {
      return;
    }
    if (notifyApp({ action: 'open_kefu', kefu_id: kefu })) {
      return;
    }
    var base = window.location.origin + '/';
    window.location.href = base + '#/pages/chatNew/chatpage?id=' + encodeURIComponent(kefu);
  };

  document.addEventListener('DOMContentLoaded', function () {
    var kefu = getQueryParam('kefu');
    if (!kefu) {
      return;
    }
    var hint = document.getElementById('kefu-hint');
    var btn = document.getElementById('kefu-btn');
    if (hint) {
      hint.style.display = 'block';
    }
    if (btn) {
      btn.style.display = 'inline-block';
    }
  });
})();
