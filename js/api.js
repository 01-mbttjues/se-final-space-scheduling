(function () {
    'use strict';
    // The existing management UI uses synchronous store methods. Keep this
    // boundary synchronous so a failed write never appears as a successful save.
    window.NCNUApi = function (action, data) {
        const xhr = new XMLHttpRequest();
        xhr.open(data === undefined ? 'GET' : 'POST', '/api?action=' + encodeURIComponent(action), false);
        xhr.setRequestHeader('X-CSRF-Token', window.NCNUBoot.csrf);
        if (data !== undefined) xhr.setRequestHeader('Content-Type', 'application/json');
        xhr.send(data === undefined ? null : JSON.stringify(data));
        let result;
        try { result = JSON.parse(xhr.responseText); }
        catch { throw new Error('無法連線資料庫，請確認 PHP 伺服器已啟動。'); }
        if (xhr.status >= 400) throw new Error(result.error || '儲存失敗');
        return result;
    };
})();
