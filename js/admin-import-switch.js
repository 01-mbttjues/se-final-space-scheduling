(function () {
    "use strict";

    const original = window.NCNUImport.render;

    window.NCNUImport.render = function (container) {
        container.replaceChildren();

        const nav = document.createElement("div");
        nav.className = "bulk-mode-nav";

        const panel = document.createElement("div");

        const fileButton = document.createElement("button");
        fileButton.type = "button";
        fileButton.textContent = "Excel / CSV 檔案匯入";

        const inputButton = document.createElement("button");
        inputButton.type = "button";
        inputButton.textContent = "樓層批量輸入";

        let active = "";

        function open(mode) {
            if (mode === active) return;

            if (active === "input" &&
                !confirm("切換模式將清除未儲存的輸入資料，確定繼續？")) {
                return;
            }

            active = mode;

            fileButton.className =
                mode === "file"
                    ? "primary-button"
                    : "secondary-button";

            inputButton.className =
                mode === "input"
                    ? "primary-button"
                    : "secondary-button";

            if (mode === "file") {
                original.call(window.NCNUImport, panel);
            } else {
                window.NCNUBulkInput.render(panel);
            }
        }

        fileButton.onclick = () => open("file");
        inputButton.onclick = () => open("input");

        nav.append(fileButton, inputButton);
        container.append(nav, panel);

        open("input");
    };
})();
