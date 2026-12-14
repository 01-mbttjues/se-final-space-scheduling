(function () {
    "use strict";

    const columns = [
        ["id", "教室編號"],
        ["name", "教室名稱"],
        ["floor", "所在樓層"],
        ["type", "空間類型"],
        ["capacity", "容納人數"],
        ["equipment", "教室設備"],
        ["description", "空間介紹"],
        ["photos", "一般照片路徑"],
        ["panorama", "360度全景照片路徑"]
    ];

    function node(tag, text, cls) {
        const el = document.createElement(tag);

        if (text !== undefined) {
            el.textContent = String(text);
        }

        if (cls) el.className = cls;

        return el;
    }

    function button(text, action, primary = false) {
        const el = node(
            "button",
            text,
            primary ? "primary-button" : "secondary-button"
        );

        el.type = "button";
        el.onclick = action;

        return el;
    }

    function makeTable(headers, rows) {
        const wrapper = node(
            "div", undefined, "table-wrapper"
        );

        const table = node("table");
        const head = node("thead");
        const body = node("tbody");
        const tr = node("tr");

        headers.forEach(h => tr.append(node("th", h)));

        head.append(tr);

        rows.forEach(row => {
            const tr = node("tr");

            row.forEach(v => tr.append(node("td", v)));

            body.append(tr);
        });

        table.append(head, body);
        wrapper.append(table);

        return wrapper;
    }

    window.NCNUBulkInput = {
        render(container) {
            const db = window.NCNUData;
            const auth = window.NCNUAuth;

            if (!auth.requireAdmin()) return;

            let floor = 2;
            let index = 0;
            let ids = [];

            const drafts = new Map();
            const added = new Map();
            const fields = {};

            container.replaceChildren();

            const root = node(
                "section", undefined, "bulk-input"
            );

            const floorNav = node(
                "div", undefined, "bulk-floor-nav"
            );

            const roomNav = node(
                "div", undefined, "bulk-room-nav"
            );

            const progress = node(
                "p", "", "bulk-progress"
            );

            const editor = node(
                "div", undefined, "bulk-editor"
            );

            const status = node(
                "p", "", "bulk-status"
            );

            status.setAttribute("role", "status");

            const preview = node("div");

            const newId = node("input");
            newId.placeholder = "新增教室編號";

            const paste = node("textarea");
            paste.rows = 7;
            paste.spellcheck = false;
            paste.placeholder =
                "從 Excel 複製資料後貼在此處\n" +
                "每個欄位使用 Tab 分隔，每筆資料換行";

            function notify(text, error = false) {
                status.textContent = text;
                status.classList.toggle("error", error);
            }

            function invalidate() {
                preview.replaceChildren();
            }

            function blank(id) {
                return {
                    id: String(id),
                    name: "",
                    floor: String(floor),
                    type: "",
                    capacity: "",
                    equipment: "",
                    description: "",
                    photos: "",
                    panorama: ""
                };
            }

            function getData(id) {
                if (drafts.has(id)) {
                    return drafts.get(id);
                }

                const old = db.get(id);

                if (!old) return blank(id);

                return {
                    ...blank(id),
                    ...old,
                    id: String(old.id),
                    floor: String(old.floor),
                    capacity: old.capacity ?? "",
                    equipment: Array.isArray(old.equipment)
                        ? old.equipment.join("、")
                        : String(old.equipment || ""),
                    photos: Array.isArray(old.photos)
                        ? old.photos.join(";")
                        : String(old.photos || ""),
                    panorama: String(old.panorama || "")
                };
            }

            function saveDraft() {
                const id = ids[index];

                if (!id || !fields.id) return;

                const data = {};

                columns.forEach(([key]) => {
                    data[key] = fields[key].value.trim();
                });

                const original = getData(id);

                const changed = columns.some(([key]) =>
                    String(original[key] ?? "") !== data[key]
                );

                if (changed || drafts.has(id)) {
                    drafts.set(id, data);
                    invalidate();
                }
            }

            function refreshIds() {
                ids = [...new Set([
                    ...db.list()
                        .filter(r => Number(r.floor) === floor)
                        .map(r => String(r.id)),
                    ...[...added.entries()]
                        .filter(([, f]) => f === floor)
                        .map(([id]) => id)
                ])].sort((a, b) =>
                    a.localeCompare(b, undefined, {
                        numeric: true
                    })
                );

                index = Math.max(
                    0, Math.min(index, ids.length - 1)
                );
            }

            function drawNav() {
                floorNav.replaceChildren();
                roomNav.replaceChildren();

                [1, 2, 3, 4, 5].forEach(n => {
                    floorNav.append(button(
                        n + "F",
                        () => {
                            saveDraft();
                            floor = n;
                            index = 0;
                            refreshIds();
                            draw();
                        },
                        floor === n
                    ));
                });

                ids.forEach((id, i) => {
                    roomNav.append(button(
                        (getData(id).name || "未命名教室") + (drafts.has(id) ? " *" : ""),
                        () => move(i),
                        index === i
                    ));
                });

                progress.textContent =
                    floor + "F｜第 " +
                    (ids.length ? index + 1 : 0) +
                    " / " + ids.length +
                    " 間｜待儲存 " +
                    drafts.size + " 筆";
            }

            function move(next) {
                saveDraft();

                if (next >= ids.length) {
                    drawNav();
                    notify("本樓層輸入完成，可切換其他樓層。");
                    return;
                }

                if (next < 0) return;

                index = next;
                draw();
                fields.name?.focus();
                fields.name?.select();
            }

            function draw() {
                drawNav();
                editor.replaceChildren();

                Object.keys(fields).forEach(
                    key => delete fields[key]
                );

                const id = ids[index];

                if (!id) {
                    editor.append(node(
                        "p",
                        "此樓層尚無教室，請新增教室編號。"
                    ));

                    return;
                }

                const data = getData(id);
                const form = node("div", undefined, "bulk-fields");
                const editable = [];

                columns.forEach(([key, label]) => {
                    const wrapper = node(
                        "div", undefined, "form-field"
                    );

                    const input = node("input");

                    input.id = "bulk-field-" + key;
                    input.value = data[key] ?? "";
                    input.autocomplete = "off";

                    if (key === "id" || key === "floor") {
                        input.readOnly = true;
                        input.tabIndex = -1;
                    } else {
                        editable.push(input);
                    }

                    if (key === "capacity") {
                        input.type = "number";
                        input.min = "0";
                        input.step = "1";
                    }

                    const title = node("label", label);
                    title.htmlFor = input.id;

                    wrapper.append(title, input);
                    form.append(wrapper);

                    fields[key] = input;
                    if (key === "id") wrapper.hidden = true;

                    input.addEventListener("input", () => {
                        saveDraft();
                        drawNav();
                    });
                });

                editable.forEach((input, i) => {
                    input.addEventListener("keydown", event => {
                        // 中文輸入法選字時不切換
                        if (event.isComposing ||
                            event.keyCode === 229) return;

                        if (event.key === "Enter") {
                            event.preventDefault();
                            move(index + 1);
                        }

                        // 最後一個欄位按 Tab 切換下一間
                        if (event.key === "Tab" &&
                            !event.shiftKey &&
                            i === editable.length - 1 &&
                            index < ids.length - 1) {

                            event.preventDefault();
                            move(index + 1);
                        }

                        // 第一個欄位 Shift+Tab 返回上一間
                        if (event.key === "Tab" &&
                            event.shiftKey &&
                            i === 0 &&
                            index > 0) {

                            event.preventDefault();
                            move(index - 1);
                            fields.panorama?.focus();
                        }
                    });
                });

                const actions = node(
                    "div", undefined, "form-actions"
                );

                const prev = button(
                    "上一間", () => move(index - 1)
                );

                prev.disabled = index === 0;

                actions.append(
                    prev,
                    button(
                        index === ids.length - 1
                            ? "完成本樓層"
                            : "下一間",
                        () => move(index + 1),
                        true
                    )
                );

                editor.append(form, actions);
            }

            function addRoom() {
                saveDraft();

                const id = newId.value.trim();

                if (!/^[a-zA-Z0-9-]{1,30}$/.test(id)) {
                    notify("教室編號格式不正確。", true);
                    return;
                }

                if (db.get(id) || added.has(id)) {
                    notify("教室編號已存在。", true);
                    return;
                }

                added.set(id, floor);
                drafts.set(id, blank(id));

                refreshIds();
                index = ids.indexOf(id);

                newId.value = "";

                invalidate();
                draw();

                fields.name?.focus();
                notify("已新增待填寫教室。");
            }

            // ====================================
            // 2. 解析 Tab 分隔的批量貼上資料
            // ====================================

            function parseTSV(text) {
                text = text.replace(/^\uFEFF/, "");

                const rows = [];
                let row = [];
                let value = "";
                let quoted = false;
                let closed = false;

                for (let i = 0; i < text.length; i++) {
                    const c = text[i];

                    if (quoted) {
                        if (c === '"') {
                            if (text[i + 1] === '"') {
                                value += '"';
                                i++;
                            } else {
                                quoted = false;
                                closed = true;
                            }
                        } else {
                            value += c;
                        }

                        continue;
                    }

                    if (closed &&
                        !["\t", "\r", "\n"].includes(c)) {
                        throw new Error("引號格式錯誤。");
                    }

                    if (c === '"' && value === "" && !closed) {
                        quoted = true;
                    } else if (c === "\t") {
                        row.push(value);
                        value = "";
                        closed = false;
                    } else if (c === "\r" || c === "\n") {
                        if (c === "\r" && text[i + 1] === "\n") {
                            i++;
                        }

                        row.push(value);
                        rows.push(row);
                        row = [];
                        value = "";
                        closed = false;
                    } else {
                        value += c;
                    }
                }

                if (quoted) {
                    throw new Error("引號未正確結束。");
                }

                if (row.length || value !== "" || closed) {
                    row.push(value);
                    rows.push(row);
                }

                return rows;
            }

            function pasteRows() {
                saveDraft();

                try {
                    const rows = parseTSV(paste.value);
                    const pending = new Map();
                    const errors = [];

                    rows.forEach((cells, i) => {
                        cells = cells.map(v => v.trim());

                        if (!cells.some(Boolean)) return;

                        // 可包含標題列
                        if (i === 0 &&
                            cells[0] === "教室名稱") {
                            return;
                        }

                        if (cells.length > 8 ||
                            cells.length < 4) {
                            errors.push(
                                "第 " + (i + 1) +
                                " 列：欄位數量錯誤"
                            );

                            return;
                        }

                        const targetId = ids[index + pending.size];

                        if (!targetId) {
                            errors.push("第 " + (i + 1) + " 列：超出本樓層教室數量");
                            return;
                        }

                        cells.unshift(targetId);

                        while (cells.length < 9) {
                            cells.push("");
                        }

                        const data = {};

                        columns.forEach(([key], j) => {
                            data[key] = cells[j];
                        });

                        data.floor = data.floor
                            .replace(/F$/i, "") || String(floor);

                        if (Number(data.floor) !== floor) {
                            errors.push(
                                "第 " + (i + 1) +
                                " 列：不屬於目前選擇的樓層"
                            );

                            return;
                        }

                        data.floor = String(floor);

                        if (!/^[a-zA-Z0-9-]{1,30}$/.test(data.id)) {
                            errors.push(
                                "第 " + (i + 1) +
                                " 列：教室編號格式錯誤"
                            );

                            return;
                        }

                        const old = db.get(data.id);

                        if ((old && Number(old.floor) !== floor) ||
                            (added.has(data.id) &&
                             added.get(data.id) !== floor)) {
                            errors.push(
                                "第 " + (i + 1) +
                                " 列：教室編號屬於其他樓層"
                            );

                            return;
                        }

                        if (pending.has(data.id)) {
                            errors.push(
                                "第 " + (i + 1) +
                                " 列：教室編號重複"
                            );

                            return;
                        }

                        pending.set(data.id, data);
                    });

                    if (errors.length) {
                        invalidate();

                        preview.append(makeTable(
                            ["貼上資料錯誤"],
                            errors.map(e => [e])
                        ));

                        notify("貼上失敗，未加入本次資料。", true);
                        return;
                    }

                    if (!pending.size) {
                        throw new Error("沒有可輸入的資料。");
                    }

                    pending.forEach((data, id) => {
                        if (!db.get(id)) {
                            added.set(id, floor);
                        }

                        drafts.set(id, data);
                    });

                    refreshIds();
                    index = ids.indexOf(
                        pending.keys().next().value
                    );

                    invalidate();
                    draw();

                    notify(
                        "已加入 " + pending.size +
                        " 筆待儲存資料。"
                    );

                } catch (error) {
                    notify(error.message, true);
                }
            }

            // ====================================
            // 3. 驗證、預覽及一次性儲存
            // ====================================

            function showPreview() {
                saveDraft();
                invalidate();

                if (!drafts.size) {
                    notify("目前沒有待儲存的資料。");
                    return;
                }

                const items = [...drafts.values()].map(
                    (room, i) => ({
                        ...room,
                        line: i + 1
                    })
                );

                try {
                    const result = db.prepareImport(
                        items, "overwrite"
                    );

                    if (result.errors.length) {
                        preview.append(
                            node("h2", "資料驗證錯誤"),
                            makeTable(
                                ["教室編號", "欄位", "原因"],
                                result.errors.map(e => [
                                    items[e.line - 1]?.id || "",
                                    e.field,
                                    e.reason
                                ])
                            )
                        );

                        notify(
                            "請修正錯誤後再儲存。",
                            true
                        );

                        return;
                    }

                    preview.append(
                        node("h2", "批量輸入預覽"),
                        makeTable(
                            [...columns.slice(1).map(c => c[1]), "操作"],
                            result.rows.map(({room, action}) => [
                                room.name,
                                room.floor + "F",
                                room.type,
                                room.capacity,
                                (room.equipment || []).join("、"),
                                room.description || "",
                                (room.photos || []).join(";"),
                                room.panorama || "",
                                action === "create" ? "新增" : "更新"
                            ])
                        )
                    );

                    const actions = node(
                        "div", undefined, "form-actions"
                    );

                    const confirm = button(
                        "確認儲存全部資料",
                        () => {
                            confirm.disabled = true;

                            try {
                                const saved = db.batchImport(
                                    items,
                                    "overwrite",
                                    "樓層批量輸入"
                                );

                                drafts.clear();
                                added.clear();

                                refreshIds();
                                draw();
                                invalidate();

                                notify(
                                    "儲存成功：新增 " +
                                    saved.created +
                                    " 筆，更新 " +
                                    saved.updated + " 筆。"
                                );

                            } catch (error) {
                                notify(error.message, true);
                                confirm.disabled = false;
                            }
                        },
                        true
                    );

                    actions.append(
                        button("返回修改", invalidate),
                        confirm
                    );

                    preview.append(actions);

                    notify("驗證通過，請確認資料內容。");

                } catch (error) {
                    notify(error.message, true);
                }
            }

            const addActions = node(
                "div", undefined, "bulk-add"
            );

            addActions.append(
                newId,
                button("新增教室", addRoom)
            );

            const pasteActions = node(
                "div", undefined, "bulk-actions"
            );

            pasteActions.append(
                button("解析貼上資料", pasteRows),
                button("清空貼上區", () => {
                    paste.value = "";
                })
            );

            const saveActions = node(
                "div", undefined, "form-actions"
            );

            saveActions.append(
                button("清除全部暫存", () => {
                    if (!confirm("確定清除尚未儲存的資料？")) {
                        return;
                    }

                    drafts.clear();
                    added.clear();

                    invalidate();
                    refreshIds();
                    draw();

                    notify("已清除暫存資料。");
                }),
                button("驗證及預覽全部資料", showPreview, true)
            );

            root.append(
                node("h2", "依樓層批量輸入"),
                floorNav,
                progress,
                roomNav,
                node(
                    "p",
                    "Tab 切換欄位｜Enter 下一間｜* 尚未儲存",
                    "field-note"
                ),
                editor,

                node("hr"),
                node("h2", "批量貼上資料"),
                node(
                    "p",
                    columns.slice(1).map(c => c[1]).join(" → "),
                    "field-note"
                ),
                paste,
                pasteActions,
                status,
                saveActions,
                preview
            );

            container.append(root);

            refreshIds();
            draw();
        }
    };
})();

