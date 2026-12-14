(function () {
    "use strict";

    function el(tag, text, cls) {
        const n = document.createElement(tag);
        if (text !== undefined) n.textContent = text;
        if (cls) n.className = cls;
        return n;
    }

    function btn(text, action, primary = false) {
        const b = el(
            "button", text,
            primary ? "primary-button" : "secondary-button"
        );
        b.type = "button";
        b.onclick = action;
        return b;
    }

    function normalize(value) {
        return String(value || "")
            .normalize("NFKC")
            .toLowerCase()
            .replace(/\s+/g, "")
            .replace(/(?:空間|教室)$/, "");
    }

    async function readPhoto(file) {
        if (!["image/jpeg", "image/png", "image/webp"]
            .includes(file.type)) {
            throw new Error("不支援的照片格式");
        }

        if (file.size > 1024 * 1024) {
            throw new Error("照片超過1MB");
        }

        const value = await new Promise((resolve, reject) => {
            const reader = new FileReader();
            reader.onload = () => resolve(reader.result);
            reader.onerror = reject;
            reader.readAsDataURL(file);
        });

        const img = new Image();

        await new Promise((resolve, reject) => {
            img.onload = resolve;
            img.onerror = () => reject(
                new Error("無法讀取照片")
            );
            img.src = value;
        });

        if (Math.abs(
            img.naturalWidth / img.naturalHeight - 2
        ) > 0.05) {
            throw new Error("照片比例不是2:1");
        }

        return value;
    }

    window.NCNUPanoramaBatch = {
        render(container) {
            if (!window.NCNUAuth.requireAdmin()) return;

            const db = window.NCNUData;

            let floor = 2;
            let items = [];
            let viewer = null;
            let revision = 0;
            let busy = false;

            container.replaceChildren();

            const root = el("section", undefined, "pano-batch");
            const floors = el("div", undefined, "panorama-floors");
            const status = el("p", "", "panorama-status");
            const table = el("div", undefined, "table-wrapper");
            const preview = el(
                "div", "選擇照片進行預覽", "panorama-preview"
            );

            status.setAttribute("role", "status");

            const files = el("input");
            files.type = "file";
            files.multiple = true;
            files.accept = "image/jpeg,image/png,image/webp";

            const folder = el("input");
            folder.type = "file";
            folder.multiple = true;
            folder.setAttribute("webkitdirectory", "");

            const policy = el("select");

            [
                ["skip", "略過已有照片的教室"],
                ["overwrite", "替換已有照片的教室"]
            ].forEach(([value, text]) => {
                const option = el("option", text);
                option.value = value;
                policy.append(option);
            });

            function notify(text, error = false) {
                status.textContent = text;
                status.classList.toggle("error", error);
            }

            function rooms() {
                return db.list()
                    .filter(r => Number(r.floor) === floor)
                    .sort((a, b) =>
                        String(a.name).localeCompare(
                            String(b.name), "zh-Hant",
                            { numeric: true }
                        )
                    );
            }

            function destroy() {
                if (viewer) {
                    try { viewer.destroy(); } catch {}
                    viewer = null;
                }

                preview.replaceChildren();
            }

            function showPhoto(item) {
                destroy();

                if (!window.pannellum) {
                    notify("Pannellum載入失敗。", true);
                    return;
                }

                try {
                    viewer = pannellum.viewer(preview, {
                        type: "equirectangular",
                        panorama: item.value,
                        autoLoad: true,
                        showControls: true,
                        mouseZoom: true,
                        draggable: true
                    });

                    viewer.on("error", () => {
                        notify("全景預覽失敗。", true);
                    });
                } catch (error) {
                    notify(error.message, true);
                }
            }

            function reset() {
                revision++;
                busy = false;
                items = [];
                files.value = "";
                folder.value = "";
                destroy();
                preview.textContent = "選擇照片進行預覽";
                draw();
            }

            function check() {
                const ids = items.map(i => i.id);

                const valid =
                    !busy &&
                    items.length > 0 &&
                    items.every(i => i.id && !i.error) &&
                    new Set(ids).size === ids.length;

                save.disabled = !valid;
            }

            function draw() {
                floors.replaceChildren();

                [1, 2, 3, 4, 5].forEach(n => {
                    floors.append(btn(n + "F", () => {
                        if (n === floor) return;

                        if (items.length &&
                            !confirm("切換樓層將清除未儲存照片，確定繼續？")) {
                            return;
                        }

                        floor = n;
                        reset();
                        notify("");
                    }, n === floor));
                });

                table.replaceChildren();

                const t = el("table");
                const head = el("thead");
                const body = el("tbody");
                const header = el("tr");

                ["照片檔名", "對應教室", "狀態", "操作"]
                    .forEach(v => header.append(el("th", v)));

                head.append(header);

                const available = rooms();

                items.forEach((item, index) => {
                    const row = el("tr");
                    const select = el("select");

                    const empty = el("option", "請選擇教室");
                    empty.value = "";
                    select.append(empty);

                    available.forEach(room => {
                        const option = el(
                            "option",
                            room.name || "未命名教室"
                        );

                        option.value = String(room.id);
                        select.append(option);
                    });

                    select.value = item.id;
                    select.disabled = Boolean(item.error);

                    const state = el("td");

                    function updateState() {
                        const room = available.find(
                            r => String(r.id) === item.id
                        );

                        state.textContent = item.error ||
                            (!room ? "待配對" :
                                room.panorama ?
                                    policy.value === "skip" ?
                                        "略過" : "替換"
                                    : "新增");
                    }

                    select.onchange = () => {
                        item.id = select.value;
                        updateState();
                        check();
                    };

                    updateState();

                    const nameCell = el("td", item.name);
                    const selectCell = el("td");
                    selectCell.append(select);

                    const actions = el("td");

                    const view = btn("預覽", () => showPhoto(item));
                    view.disabled = Boolean(item.error);

                    actions.append(
                        view,
                        btn("移除", () => {
                            items.splice(index, 1);
                            destroy();
                            draw();
                        })
                    );

                    row.append(
                        nameCell, selectCell, state, actions
                    );

                    body.append(row);
                });

                t.append(head, body);
                table.append(t);

                check();
            }

            async function load(list) {
                const token = ++revision;
                busy = true;
                check();

                const available = rooms();
                const incoming = [];

                notify("正在檢查照片...");

                for (const file of list) {
                    if (token !== revision ||
                        !root.isConnected) return;

                    const item = {
                        name: file.name,
                        id: "",
                        value: "",
                        error: ""
                    };

                    try {
                        item.value = await readPhoto(file);

                        const name = normalize(
                            file.name.replace(/\.[^.]+$/, "")
                        );

                        const matches = available.filter(room =>
                            normalize(room.id) === name ||
                            normalize(room.name) === name
                        );

                        if (matches.length === 1) {
                            item.id = String(matches[0].id);
                        }

                    } catch (error) {
                        item.error =
                            error.message || "照片讀取失敗";
                    }

                    incoming.push(item);
                }

                if (token !== revision ||
                    !root.isConnected) return;

                items = incoming;
                busy = false;

                destroy();
                draw();

                notify(
                    "已載入 " + items.length +
                    " 張照片，請確認教室配對。"
                );
            }

            files.onchange = () => {
                if (files.files.length) load([...files.files]);
            };

            folder.onchange = () => {
                const list = [...folder.files].filter(
                    f => /\.(jpg|jpeg|png|webp)$/i.test(f.name)
                );

                if (list.length) {
                    load(list);
                } else {
                    notify("資料夾內沒有支援的照片。", true);
                }
            };

            policy.onchange = draw;

            const save = btn("確認批量匯入", () => {
                if (save.disabled) return;

                if (!confirm("確定儲存全部配對照片？")) return;

                try {
                    const result = db.batchPanorama(
                        items, policy.value
                    );

                    reset();

                    notify(
                        "匯入完成｜新增 " + result.created +
                        "｜替換 " + result.updated +
                        "｜略過 " + result.skipped
                    );

                } catch (error) {
                    notify(
                        "匯入失敗：" + error.message,
                        true
                    );
                }
            }, true);

            const controls = el(
                "div", undefined, "panorama-actions"
            );

            controls.append(
                btn("取消匯入", () => {
                    reset();
                    notify("已取消匯入。");
                }),
                save
            );

            root.append(
                el("h2", "依樓層批量匯入"),
                floors,
                el("label", "選擇多張照片"),
                files,
                el("label", "選擇照片資料夾"),
                folder,
                el("p",
                    "檔名依教室名稱或編號自動配對，單張限1MB。",
                    "field-note"
                ),
                el("label", "重複照片處理方式"),
                policy,
                status,
                table,
                preview,
                controls
            );

            container.append(root);

            const observer = new MutationObserver(() => {
                if (!root.isConnected) {
                    revision++;
                    destroy();
                    observer.disconnect();
                }
            });

            observer.observe(document.body, {
                childList: true,
                subtree: true
            });

            draw();
        }
    };

    // 保留原有單張照片管理
    const original = window.NCNUPanorama.render;

    window.NCNUPanorama.render = function (container) {
        container.replaceChildren();

        const nav = el(
            "div", undefined, "panorama-mode-nav"
        );

        const panel = el("div");

        let active = "";

        const single = btn(
            "單張照片管理", () => open("single")
        );

        const batch = btn(
            "批量匯入", () => open("batch")
        );

        function open(mode) {
            if (active === mode) return;

            if (active &&
                !confirm("切換模式將清除未儲存設定，確定繼續？")) {
                return;
            }

            active = mode;

            single.className = mode === "single"
                ? "primary-button" : "secondary-button";

            batch.className = mode === "batch"
                ? "primary-button" : "secondary-button";

            if (mode === "single") {
                original.call(window.NCNUPanorama, panel);
            } else {
                window.NCNUPanoramaBatch.render(panel);
            }
        }

        nav.append(single, batch);
        container.append(nav, panel);

        open("batch");
    };

})();
