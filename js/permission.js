(function () {
    "use strict";
    function normalize(value) {
        return String(value || "").trim().toLowerCase();
    }

    function classifyAccount(account) {
        account = normalize(account);

        if (/^[a-z0-9._-]+@mail\.ncnu\.edu\.tw$/i.test(account)) {
            return "staff";
        }

        if (/^s\d+@mail1\.ncnu\.edu\.tw$/i.test(account)) {
            return "student";
        }

        return null;
    }

    function identityLabel(identity) {
        return identity === "staff"
            ? "教職員"
            : identity === "student"
                ? "學生"
                : "未知身分";
    }


    let current = window.NCNUBoot.user;
    const api = window.NCNUApi;
    function currentUser() { return current; }
    function isAdmin() { return current?.role === "admin"; }
    function login(account, password) {
        const result = api("login", {account, password});
        if (result.status === "success") current = result.user;
        return result;
    }
    function logout() {
        const result = api("logout", {});
        window.NCNUBoot.csrf = result.csrf;
        current = null;
    }
    function requireAdmin() {
        if (!isAdmin()) { location.replace("/login.html"); return false; }
        return true;
    }
    window.NCNUAuth = {
        classifyAccount, identityLabel, currentUser, isAdmin, login, logout, requireAdmin,
        verifySchool: (account, password) => api("verify", {account, password}).valid,
        isRegistered: account => api("registered", {account}).registered,
        register: (account, password, data) => api("register", {account, password, data})
    };
})();
