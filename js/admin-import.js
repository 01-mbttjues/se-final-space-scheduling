(function () {
    "use strict";

    const columns = [
        ["教室編號", "id"],
        ["教室名稱", "name"],
        ["所在樓層", "floor"],
        ["空間類型", "type"],
        ["容納人數", "capacity"],
        ["教室設備", "equipment"],
        ["空間介紹", "description"],
        ["一般照片路徑", "photos"],
        ["360度全景照片路徑", "panorama"],
        ["平面圖X座標", "x"],
        ["平面圖Y座標", "y"]
    ];

    const headers = columns.map(c => c[0]);

    function node(tag, text, className) {
        const el = document.createElement(tag);

        if (text !== undefined) {
            el.textContent = String(text);
        }

        if (className) el.className = className;

        return el;
    }

    function button(text, action, primary = false) {
        const el = node(
            "button",
            text,
            primary ? "primary-button" : "secondary-button"
        );

        el.type = "button";
        el.addEventListener("click", action);

        return el;
    }

    function download(content, filename, type) {
        const blob = new Blob([content], { type });
        const url = URL.createObjectURL(blob);

        const link = document.createElement("a");
        link.href = url;
        link.download = filename;
        link.click();

        setTimeout(() => URL.revokeObjectURL(url), 1000);
    }

    function requireExcel() {
        if (!window.XLSX) {
            throw new Error(
                "Excel元件載入失敗，請確認網路連線。"
            );
        }
    }

    function downloadTemplate(format) {
        if (format === "csv") {
            download(
                "\uFEFF" + headers.join(",") + "\r\n",
                "教室資料匯入範本.csv",
                "text/csv;charset=utf-8"
            );

            return;
        }

        requireExcel();

        const book = XLSX.utils.book_new();

        const sheet = XLSX.utils.aoa_to_sheet([
            headers
        ]);

        sheet["!cols"] = headers.map(
            () => ({ wch: 22 })
        );

        XLSX.utils.book_append_sheet(
            book, sheet, "教室資料"
        );

        XLSX.writeFile(book, "教室資料匯入範本.xlsx");
    }

    // CSV解析：支援引號、逗號及欄位內換行
    function parseCSV(text) {
        text = text.replace(/^\uFEFF/, "");

        const rows = [];
        let row = [];
        let value = "";
        let quoted = false;
        let closed = false;

        for (let i = 0; i < text.length; i++) {
            const char = text[i];

            if (quoted) {
                if (char === '"') {
                    if (text[i + 1] === '"') {
                        value += '"';
                        i++;
                    } else {
                        quoted = false;
                        closed = true;
                    }
                } else {
                    value += char;
                }

                continue;
            }

            if (closed &&
                char !== "," &&
                char !== "\r" &&
                char !== "\n") {
                throw new Error("CSV引號後有不合法內容。");
            }

            if (char === '"') {
                if (value !== "" || closed) {
                    throw new Error("CSV引號格式錯誤。");
                }

                quoted = true;

            } else if (char === ",") {
                row.push(value);
                value = "";
                closed = false;

            } else if (char === "\r" || char === "\n") {
                if (char === "\r" && text[i + 1] === "\n") {
                    i++;
                }

                row.push(value);
                rows.push(row);

                row = [];
                value = "";
                closed = false;

            } else {
                value += char;
            }
        }

        if (quoted) {
            throw new Error("CSV引號未正確結束。");
        }

        if (row.length || value !== "" || closed) {
            row.push(value);
            rows.push(row);
        }

        return rows;
    }

    async function parseFile(file) {
        if (file.size > 10 * 1024 * 1024) {
            throw new Error("檔案不得超過10MB。");
        }

        let matrix;

        if (/\.csv$/i.test(file.name)) {
            const buffer = await file.arrayBuffer();

            const text = new TextDecoder(
                "utf-8", { fatal: true }
            ).decode(buffer);

            matrix = parseCSV(text);

        } else if (/\.xlsx$/i.test(file.name)) {
            requireExcel();

            const book = XLSX.read(
                await file.arrayBuffer(),
                { type: "array" }
            );

            const sheet = book.Sheets[book.SheetNames[0]];

            matrix = XLSX.utils.sheet_to_json(sheet, {
                header: 1,
                defval: "",
                raw: false,
                blankrows: true
            });

        } else {
            throw new Error("僅支援.xlsx及.csv檔案。");
        }

        if (!matrix.length) {
            throw new Error("檔案內容為空。");
        }

        const names = matrix[0].map(
            v => String(v).trim()
        );

        if (new Set(names).size !== names.length) {
            throw new Error("欄位名稱重複。");
        }

        const missing = headers.filter(
            name => !names.includes(name)
        );

        const unknown = names.filter(
            name => !headers.includes(name)
        );

        if (missing.length) {
            throw new Error(
                "缺少欄位：" + missing.join("、")
            );
        }

        if (unknown.length) {
            throw new Error(
                "未知欄位：" + unknown.join("、")
            );
        }

        const items = [];

        matrix.slice(1).forEach((row, index) => {
            if (!row.some(v => String(v).trim() !== "")) {
                return;
            }

            if (row.length > names.length) {
                throw new Error(
                    "第" + (index + 2) + "列欄位數量錯誤。"
                );
            }

            const item = { line: index + 2 };

            columns.forEach(([label, key]) => {
                item[key] = String(
                    row[names.indexOf(label)] ?? ""
                ).trim();
            });

            items.push(item);
        });

        if (!items.length) {
            throw new Error("檔案內沒有教室資料。");
        }

        if (items.length > 5000) {
            throw new Error("單次最多匯入5000筆。");
        }

        return items;
    }

    function makeTable(headers, rows) {
        const wrapper = node("div", undefined, "table-wrapper");
        const table = node("table");
        const head = node("thead");
        const body = node("tbody");
        const tr = node("tr");

        headers.forEach(v => tr.appendChild(node("th", v)));

        head.appendChild(tr);

        rows.forEach(row => {
            const tr = node("tr");

            row.forEach(value => {
                tr.appendChild(node("td", value ?? ""));
            });

            body.appendChild(tr);
        });

        table.append(head, body);
        wrapper.appendChild(table);

        return wrapper;
    }

    window.NCNUImport = {
        render(container) {
            const db = window.NCNUData;

            let items = [];
            let filename = "";
            let revision = 0;

            container.replaceChildren();

            const root = node(
                "div", undefined, "batch-import"
            );

            container.appendChild(root);

            const steps = node(
                "div",
                "1. 上傳檔案　→　2. 驗證預覽　→　3. 確認匯入",
                "import-steps"
            );

            const status = node("p", "", "import-status");
            status.setAttribute("role", "status");

            const output = node("div");

            function notify(text, error = false) {
                status.textContent = text;
                status.classList.toggle("error", error);
            }

            function template(format) {
                try {
                    downloadTemplate(format);
                } catch (error) {
                    notify(error.message, true);
                }
            }

            const templates = node(
                "div", undefined, "import-actions"
            );

            templates.append(
                button("下載 Excel 範本", () => template("xlsx")),
                button("下載 CSV 範本", () => template("csv"))
            );

            const upload = node(
                "div", undefined, "import-upload"
            );

            const input = node("input");
            input.type = "file";
            input.accept = ".xlsx,.csv";
            input.id = "import-file";

            const label = node("label", "選擇匯入檔案");
            label.htmlFor = input.id;

            upload.append(
                label,
                input,
                node(
                    "p",
                    "支援Excel及UTF-8 CSV，單次最多5000筆、10MB。",
                    "field-note"
                )
            );

            const policy = node("select");

            [
                ["skip", "略過重複資料"],
                ["overwrite", "覆蓋更新現有資料"]
            ].forEach(([value, text]) => {
                const option = node("option", text);
                option.value = value;
                policy.appendChild(option);
            });

            policy.id = "import-policy";

            const policyLabel = node(
                "label", "重複資料處理方式"
            );

            policyLabel.htmlFor = policy.id;

            root.append(
                steps,
                node("h2", "下載標準格式範本"),
                templates,
                upload,
                policyLabel,
                policy,
                status,
                output
            );

            function reset() {
                revision++;
                items = [];
                filename = "";
                input.value = "";
                output.replaceChildren();
                notify("");
            }

            function showPreview() {
                output.replaceChildren();

                if (!items.length) return;

                let preview;

                try {
                    preview = db.prepareImport(
                        items, policy.value
                    );
                } catch (error) {
                    notify(error.message, true);
                    return;
                }

                if (preview.errors.length) {
                    notify(
                        "驗證失敗，共 " +
                        preview.errors.length +
                        " 項錯誤，尚未寫入資料。",
                        true
                    );

                    output.append(
                        node("h2", "資料驗證錯誤"),
                        makeTable(
                            ["列數", "錯誤欄位", "錯誤原因"],
                            preview.errors.map(e => [
                                e.line, e.field, e.reason
                            ])
                        )
                    );

                    return;
                }

                const counts = {
                    create: 0,
                    update: 0,
                    skip: 0
                };

                preview.rows.forEach(r => counts[r.action]++);

                notify("資料驗證通過，請確認匯入內容。");

                output.append(
                    node("h2", "匯入預覽"),
                    node(
                        "p",
                        "檔案：" + filename +
                        "｜總筆數：" + preview.total
                    ),
                    node(
                        "p",
                        "新增 " + counts.create +
                        " 筆｜更新 " + counts.update +
                        " 筆｜略過 " + counts.skip + " 筆"
                    ),
                    makeTable(
                        [
                            "列數", "教室編號", "教室名稱",
                            "樓層", "類型", "容納人數", "處理方式"
                        ],
                        preview.rows.map(({ line, room, action }) => [
                            line,
                            room.id,
                            room.name,
                            room.floor + "F",
                            room.type,
                            room.capacity,
                            {
                                create: "新增",
                                update: "更新",
                                skip: "略過"
                            }[action]
                        ])
                    )
                );

                const actions = node(
                    "div", undefined, "form-actions"
                );

                const confirm = button(
                    "確認匯入",
                    () => {
                        confirm.disabled = true;

                        try {
                            const result = db.batchImport(
                                items,
                                policy.value,
                                filename
                            );

                            items = [];
                            input.value = "";

                            showResult(result);

                        } catch (error) {
                            notify(
                                "匯入失敗：" + error.message,
                                true
                            );

                            confirm.disabled = false;
                        }
                    },
                    true
                );

                actions.append(
                    button("取消匯入", reset),
                    confirm
                );

                output.appendChild(actions);
            }

            function showResult(result) {
                output.replaceChildren();

                notify("批量匯入完成。");

                output.append(
                    node("h2", "匯入結果"),
                    makeTable(
                        ["項目", "結果"],
                        [
                            ["匯入檔案", result.filename],
                            ["操作人員", result.operator],
                            ["匯入時間",
                                new Date(result.time)
                                    .toLocaleString("zh-TW")],
                            ["資料總筆數", result.total],
                            ["成功匯入", result.success],
                            ["新增資料", result.created],
                            ["更新資料", result.updated],
                            ["略過資料", result.skipped],
                            ["失敗資料", result.failed]
                        ]
                    )
                );

                const actions = node(
                    "div", undefined, "form-actions"
                );

                actions.append(
                    button("再次匯入", reset),
                    button("返回空間管理", () => {
                        document.querySelector(
                            '[data-page="unified"]'
                        )?.click();
                    }, true)
                );

                output.appendChild(actions);
            }

            input.addEventListener("change", async () => {
                const token = ++revision;

                items = [];
                filename = "";
                output.replaceChildren();

                const file = input.files[0];

                if (!file) {
                    notify("");
                    return;
                }

                notify("正在解析檔案...");

                try {
                    const parsed = await parseFile(file);

                    if (token !== revision || !root.isConnected) {
                        return;
                    }

                    items = parsed;
                    filename = file.name;

                    showPreview();

                } catch (error) {
                    if (token !== revision) return;

                    notify(error.message, true);
                }
            });

            policy.addEventListener("change", showPreview);
        }
    };

})();


