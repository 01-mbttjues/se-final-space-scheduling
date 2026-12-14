document.addEventListener("DOMContentLoaded", function () {

    "use strict";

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

        name.textContent = user.account + "｜" + auth.identityLabel(user.identity) + (user.role === "admin" ? "｜管理員" : "");

        group.appendChild(name);

        if (auth.isAdmin()) {
            link("後台管理", "admin/index.html");
        }

        const logout = link("登出", "index.html");

        logout.addEventListener("click", function () {
            auth.logout();
        });

    } else {

        link("帳號登入", "login.html");
        link("帳號註冊", "register.html");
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


