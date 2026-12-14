document.addEventListener("DOMContentLoaded", function () {
    "use strict";

    const auth = window.NCNUAuth;
    const form = document.getElementById("login-form");
    const account = document.getElementById("account");
    const password = document.getElementById("password");
    const message = document.getElementById("auth-message");

    if (!form || !account || !password || !message) return;

    account.type = "email";
    account.required = true;
    password.required = true;

    account.placeholder = "請輸入完整學校電子郵件";
    password.placeholder = "請輸入本站密碼";

    const identity = document.createElement("p");
    identity.className = "account-identity";
    identity.setAttribute("aria-live", "polite");

    account.after(identity);

    function updateIdentity() {
        const kind = auth.classifyAccount(account.value);

        identity.textContent = kind
            ? "使用者身分：" + auth.identityLabel(kind)
            : "請輸入正確的學校電子郵件格式。";

        identity.classList.toggle("valid", Boolean(kind));
    }

    function showMessage(text) {
        message.textContent = text;
        message.hidden = false;
    }

    if (new URLSearchParams(location.search)
        .get("registered") === "1") {
        showMessage("註冊成功，請等待管理員核准後再登入。");
    }

    account.addEventListener("input", updateIdentity);

    document.querySelectorAll(".password-toggle")
        .forEach(button => {
            button.addEventListener("click", function () {
                const visible = password.type === "password";

                password.type = visible ? "text" : "password";
                button.textContent = visible ? "隱藏" : "顯示";
            });
        });

    form.addEventListener("submit", function (event) {
        event.preventDefault();
        message.hidden = true;

        const id = account.value.trim().toLowerCase();
        const secret = password.value;

        password.value = "";
        password.type = "password";

        document.querySelectorAll(".password-toggle")
            .forEach(button => button.textContent = "顯示");

        try {
            const result = auth.login(id, secret);

            switch (result.status) {
                case "pending":
                    showMessage("帳號尚待管理員核准。");
                    break;
                case "rejected":
                    showMessage("帳號未通過審核，請聯絡管理員。");
                    break;
                case "required":
                    showMessage("請完整填寫帳號及密碼。");
                    break;

                case "invalid-format":
                    showMessage("學校帳號格式不正確。");
                    account.focus();
                    break;

                case "invalid":
                    showMessage("登入失敗，請重新確認帳號及密碼。");
                    password.focus();
                    break;

                case "unregistered":
                    location.href =
                        "register.html?account=" +
                        encodeURIComponent(id);
                    break;

                case "success":
                    location.replace(
                        result.user.role === "admin"
                            ? "admin/index.html"
                            : "index.html"
                    );
                    break;
            }

        } catch (error) {
            showMessage(error.message);
        }
    });

    updateIdentity();
});
