document.addEventListener("DOMContentLoaded", function () {

    "use strict";

    // The shared PHP header already renders identity and navigation.
    if (document.querySelector("header.top")) return;

    const auth = window.NCNUAuth;

    if (!auth) return;

    const user = auth.currentUser();

    const nav = document.querySelector("header nav") ||
                document.querySelector("header");

    if (!nav) return;

    if (document.getElementById("ncnu-auth-nav")) return;

    const group = document.createElement("span");

    group.id = "ncnu-auth-nav";

    group.style.cssText =
        "display:inline-flex;align-items:center;" +
        "flex-wrap:wrap;gap:16px;font-size:14px;";

    function link(label, href) {

        const node = document.createElement("a");

        node.textContent = label;
        node.href = href;
        node.style.color = "inherit";

        group.appendChild(node);

        return node;
    }

    if (user) {

        const name = document.createElement("span");

        name.textContent = (user.name || user.email) + "｜" +
            ({admin: "管理員", teacher: "老師", borrower: "借用者"}[user.role] || "");

        group.appendChild(name);

        if (auth.isAdmin()) {
            link("空間管理", "/?page=spaces-admin");
        }

        const logout = link("登出", "/");
        logout.addEventListener("click", function (event) {
            event.preventDefault();
            auth.logout();
        });

    } else {

        link("帳號登入", "/?page=login");
        link("帳號註冊", "/?page=register");
    }

    // 隱藏原導覽列內重複的登入及註冊入口
    nav.querySelectorAll("a").forEach(node => {

        const text = node.textContent.trim();

        if (["登入", "帳號登入", "註冊", "帳號註冊"]
            .includes(text)) {

            node.hidden = true;
            node.style.display = "none";
        }
    });

    nav.appendChild(group);

});
