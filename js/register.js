document.addEventListener("DOMContentLoaded", function () {
    "use strict";

    const auth = window.NCNUAuth;
    const $ = id => document.getElementById(id);

    const verifyForm = $("verify-form");
    const profileForm = $("profile-form");
    const successSection = $("success-section");

    let verified = null;

    function showMessage(text) {
        $("auth-message").textContent = text;
        $("auth-message").hidden = false;
    }

    function clearMessage() {
        $("auth-message").hidden = true;
        $("auth-message").textContent = "";
    }

    function setStep(step) {
        verifyForm.hidden = step !== 1;
        profileForm.hidden = step !== 2;
        successSection.hidden = step !== 3;

        document.querySelectorAll("[data-step]")
            .forEach(item => {
                item.classList.toggle(
                    "active",
                    Number(item.dataset.step) === step
                );
            });
    }

    function updateIdentity() {
        const identity = auth.classifyAccount(
            $("account").value
        );

        $("identity-note").textContent = identity
            ? "使用者身分：" + auth.identityLabel(identity)
            : "請輸入正確的學校電子郵件格式。";

        $("existing-account").hidden = true;
    }

    $("account").value =
        new URLSearchParams(location.search)
            .get("account") || "";

    $("account").addEventListener("input", updateIdentity);

    $("toggle-password").addEventListener("click", function () {
        const input = $("password");
        const visible = input.type === "password";

        input.type = visible ? "text" : "password";
        this.textContent = visible ? "隱藏" : "顯示";
    });

    verifyForm.addEventListener("submit", function (event) {
        event.preventDefault();
        clearMessage();

        verified = null;
        $("existing-account").hidden = true;

        const account = $("account").value.trim().toLowerCase();
        const password = $("password").value;

        $("password").value = "";
        $("password").type = "password";
        $("toggle-password").textContent = "顯示";

        try {
            if (!auth.verifySchool(account, password)) {
                showMessage("帳號格式確認失敗，請重新輸入帳號及密碼。");
                $("password").focus();
                return;
            }

            // 驗證成功後，先檢查註冊狀態
            if (auth.isRegistered(account)) {
                $("existing-account").hidden = false;
                return;
            }

            const identity = auth.classifyAccount(account);

            // 註冊密碼僅暫存在頁面記憶體
            verified = { account, password, identity };

            profileForm.reset();

            $("verified-account").value = account;
            $("verified-identity").value =
                auth.identityLabel(identity);

            $("email").value = account;

            const student = identity === "student";

            $("identifier-label").textContent =
                student ? "學號" : "教職員編號";

            $("identifier").readOnly = student;

            $("identifier").value = student
                ? account.split("@")[0].slice(1)
                : "";

            setStep(2);
            $("display-name").focus();

        } catch (error) {
            showMessage("無法讀取註冊資料：" + error.message);
        }
    });

    profileForm.addEventListener("submit", function (event) {
        event.preventDefault();
        clearMessage();

        if (!verified) {
            setStep(1);
            showMessage("請重新進行帳號格式確認。");
            return;
        }

        const submit = profileForm.querySelector(
            'button[type="submit"]'
        );

        submit.disabled = true;

        try {
            const user = auth.register(
                verified.account,
                verified.password,
                {
                    name: $("display-name").value,
                    identifier: $("identifier").value,
                    email: $("email").value,
                    consent: $("consent").checked
                }
            );

            verified = null;
            auth.logout();

            $("success-name").textContent =
                user.name + "，您的帳號已建立，請等待管理員核准後再登入。";

            profileForm.reset();
            setStep(3);

        } catch (error) {
            showMessage(error.message);

            if (error.message.includes("已註冊")) {
                verified = null;
                setStep(1);
                $("existing-account").hidden = false;
            }

        } finally {
            submit.disabled = false;
        }
    });

    $("back-button").addEventListener("click", function () {
        verified = null;
        profileForm.reset();
        clearMessage();
        setStep(1);
        $("account").focus();
    });

    window.addEventListener("pagehide", function () {
        verified = null;
        $("password").value = "";
    });

    updateIdentity();
    setStep(1);
});
