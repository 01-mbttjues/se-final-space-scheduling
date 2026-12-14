(function () {
    "use strict";
    const current = window.NCNUBoot.user;
    function currentUser() { return current; }
    function isAdmin() { return current?.role === "admin"; }
    function logout() {
        const form = document.createElement("form");
        form.method = "post";
        form.action = "/?page=logout";
        const csrf = document.createElement("input");
        csrf.type = "hidden";
        csrf.name = "csrf";
        csrf.value = window.NCNUBoot.csrf;
        form.appendChild(csrf);
        document.body.appendChild(form);
        form.submit();
    }
    function requireAdmin() {
        if (!isAdmin()) { location.replace("/?page=login"); return false; }
        return true;
    }
    window.NCNUAuth = {
        currentUser, isAdmin, logout, requireAdmin
    };
})();
