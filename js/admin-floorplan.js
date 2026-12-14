(function () {
    "use strict";

    const db = window.NCNUFloorplans;

    function el(tag, text, cls) {
        const node = document.createElement(tag);

        if (text !== undefined) {
            node.textContent = text;
        }

        if (cls) node.className = cls;

        return node;
    }

    function button(text, action, cls) {
        const node = el(
            "button",
            text,
            cls || "secondary-button"
        );

        node.type = "button";
        node.onclick = action;

        return node;
    }

    window.NCNUFloorplanAdmin = {
        async render(container, options = {}) {
            if (!window.NCNUAuth.requireAdmin()) return;

            container.replaceChildren();

            const root = el(
                "section", undefined, "fp-admin"
            );

            container.append(root);

            let floor = Number(options.floor) || 2;
            let mode = "single";
            let pending = [];
            let previewURL = "";
            let zoom = 1;
            let x = 0;
            let y = 0;
            let drag = null;
            let busy = false;
            let revision = 0;

            const nav = el("div", undefined, "fp-nav");
            const floorNav = el("div", undefined, "fp-nav");
            const layout = el("div", undefined, "fp-layout");
            const left = el("div", undefined, "fp-left");
            const right = el("div", undefined, "fp-right");
            const canvas = el("div", undefined, "fp-canvas");
            const image = el("img");
            const empty = el(
                "p", "尚未提供平面圖", "fp-empty"
            );

            const toolbar = el(
                "div", undefined, "fp-toolbar"
            );

            const percent = el("span", "100%");
            const status = el("p", "", "fp-status");

            status.setAttribute("role", "status");

            image.draggable = false;
            image.alt = "樓層平面圖預覽";

            function notify(text, error = false) {
                status.textContent = text;
                status.classList.toggle("error", error);
            }

            function transform() {
                image.style.transform =
                    "translate(" + x + "px," + y +
                    "px) scale(" + zoom + ")";

                percent.textContent =
                    Math.round(zoom * 100) + "%";
            }

            function resetZoom() {
                zoom = 1;
                x = 0;
                y = 0;
                transform();
            }

            function changeZoom(delta) {
                zoom = Math.max(
                    0.5, Math.min(5, zoom + delta)
                );

                transform();
            }

            canvas.addEventListener("wheel", event => {
                if (image.hidden) return;

                event.preventDefault();

                changeZoom(event.deltaY < 0 ? 0.15 : -0.15);
            }, { passive: false });

            canvas.addEventListener("pointerdown", event => {
                if (event.button !== 1 &&
                    event.pointerType !== "touch") return;

                event.preventDefault();

                drag = {
                    id: event.pointerId,
                    x: event.clientX - x,
                    y: event.clientY - y
                };

                canvas.setPointerCapture(event.pointerId);
                canvas.classList.add("dragging");
            });

            canvas.addEventListener("pointermove", event => {
                if (!drag ||
                    drag.id !== event.pointerId) return;

                x = event.clientX - drag.x;
                y = event.clientY - drag.y;

                transform();
            });

            function stopDrag() {
                drag = null;
                canvas.classList.remove("dragging");
            }

            canvas.addEventListener("pointerup", stopDrag);
            canvas.addEventListener("pointercancel", stopDrag);
            canvas.addEventListener("lostpointercapture", stopDrag);

            canvas.addEventListener("auxclick", event => {
                if (event.button === 1) event.preventDefault();
            });

            function preview(src, file = null) {
                if (previewURL) {
                    URL.revokeObjectURL(previewURL);
                    previewURL = "";
                }

                if (file) {
                    previewURL = URL.createObjectURL(file);
                    src = previewURL;
                }

                image.hidden = !src;
                empty.hidden = Boolean(src);

                if (src) {
                    image.src = src;
                } else {
                    image.removeAttribute("src");
                }

                resetZoom();
            }

            toolbar.append(
                button("-", () => changeZoom(-0.2)),
                percent,
                button("+", () => changeZoom(0.2)),
                button("重設", resetZoom)
            );

            canvas.append(image, empty);

            left.append(
                canvas,
                toolbar,
                el("p",
                    "滾輪縮放｜中鍵拖曳｜手機觸控移動",
                    "field-note"
                )
            );

            layout.append(left, right);

            root.append(nav, floorNav, layout, status);

            function discard() {
                if (busy) return false;

                if (pending.length &&
                    !confirm("放棄尚未儲存的平面圖？")) {
                    return false;
                }

                revision++;
                pending = [];
                return true;
            }

            function drawNav() {
                nav.replaceChildren();

                [
                    ["single", "樓層管理"],
                    ["batch", "批量匯入"]
                ].forEach(([value, label]) => {
                    nav.append(button(label, () => {
                        if (mode === value) return;
                        if (!discard()) return;

                        mode = value;
                        draw();
                    }, mode === value
                        ? "primary-button"
                        : "secondary-button"
                    ));
                });

                floorNav.replaceChildren();
                floorNav.hidden = mode === "batch";

                [1, 2, 3, 4, 5].forEach(n => {
                    floorNav.append(button(n + "F", () => {
                        if (n === floor) return;
                        if (!discard()) return;

                        floor = n;
                        draw();
                    }, n === floor
                        ? "primary-button"
                        : "secondary-button"
                    ));
                });
            }

            function fileInput(multiple) {
                const input = el("input");

                input.type = "file";
                input.multiple = multiple;

                input.accept =
                    ".svg,.png,.jpg,.jpeg,.webp";

                input.disabled = busy;

                return input;
            }

            async function save(items, question) {
                if (busy) return;

                if (!confirm(question)) return;

                busy = true;
                notify("正在儲存平面圖...");

                right.querySelectorAll(
                    "button,input,select"
                ).forEach(node => node.disabled = true);

                try {
                    await db.commit(items);
                    pending = [];
                    notify("平面圖更新成功。");

                } catch (error) {
                    notify(
                        "更新失敗：" + error.message,
                        true
                    );

                } finally {
                    busy = false;

                    if (root.isConnected) draw();
                }
            }

            function drawSingle() {
                const item = db.get(floor);
                const selected = pending[0];

                preview(
                    item.image
                        ? item.custom
                            ? item.image
                            : "../" + item.image
                        : "",
                    selected ? selected.file : null
                );

                right.append(
                    el("h2", floor + "F 平面圖設定"),
                    el("p", "目前狀態：" + (
                        item.deleted ? "已移除" :
                        item.custom ? "自訂平面圖" :
                        item.image ? "原始平面圖" :
                        "尚未提供"
                    )),
                    el("p", "檔案名稱：" +
                        (item.filename || "無")),
                    el("p",
                        db.hasOriginalHotspots(floor)
                            ? "教室熱區：原始熱區已啟用"
                            : "教室熱區：等待重新定位",
                        "field-note"
                    )
                );

                const input = fileInput(false);

                input.onchange = async () => {
                    const file = input.files[0];

                    if (!file) return;

                    const token = ++revision;

                    try {
                        await db.validate(file);

                        if (token !== revision ||
                            !root.isConnected) return;

                        pending = [{
                            floor,
                            action: "save",
                            file
                        }];

                        notify("請確認預覽後儲存。");
                        draw();

                    } catch (error) {
                        if (token === revision) {
                            notify(error.message, true);
                        }
                    }
                };

                right.append(
                    el("h3", "新增或替換平面圖"),
                    input
                );

                if (selected) {
                    right.append(
                        el("p", selected.file.name),
                        el("p",
                            "替換後將停用原有教室熱區。",
                            "field-note"
                        ),
                        button("確認儲存", () => save(
                            pending,
                            "確定儲存新版平面圖？"
                        ), "primary-button"),
                        button("取消上傳", () => {
                            revision++;
                            pending = [];
                            draw();
                        })
                    );
                }

                const actions = el(
                    "div", undefined, "fp-actions"
                );

                const remove = button(
                    "刪除平面圖",
                    () => save(
                        [{ floor, action: "delete" }],
                        "確定移除此樓層平面圖？"
                    ),
                    "danger-button"
                );

                remove.disabled = !item.image || busy;

                const restore = button(
                    "恢復原始版本",
                    () => save(
                        [{ floor, action: "restore" }],
                        "確定恢復原始平面圖？"
                    )
                );

                restore.disabled = !item.custom || busy;

                actions.append(remove, restore);

                right.append(actions);
            }

            function detectFloor(filename) {
                const name = filename.normalize("NFKC");

                const match = name.match(
                    /(?:floor[\s_-]*([1-5])|([1-5])[\s_-]*F)/i
                );

                if (match) {
                    return Number(match[1] || match[2]);
                }

                const chinese = name.match(
                    /([一二三四五])樓/
                );

                return chinese
                    ? "一二三四五".indexOf(chinese[1]) + 1
                    : 0;
            }

            function drawBatch() {
                right.append(
                    el("h2", "批量匯入平面圖"),
                    el("p",
                        "選取多張圖片，確認各自對應樓層。"
                    )
                );

                const input = fileInput(true);

                input.onchange = async () => {
                    const files = [...input.files];

                    if (!files.length) return;

                    const token = ++revision;
                    const incoming = [];

                    for (const file of files) {
                        const item = {
                            file,
                            floor: detectFloor(file.name),
                            action: "save",
                            error: ""
                        };

                        try {
                            await db.validate(file);
                        } catch (error) {
                            item.error = error.message;
                        }

                        incoming.push(item);
                    }

                    if (token !== revision ||
                        !root.isConnected) return;

                    pending = incoming;
                    draw();
                };

                right.append(input);

                const rows = el(
                    "div", undefined, "fp-batch-list"
                );

                pending.forEach((item, index) => {
                    const row = el(
                        "div", undefined, "fp-batch-row"
                    );

                    const select = el("select");

                    [0, 1, 2, 3, 4, 5].forEach(n => {
                        const option = el(
                            "option",
                            n ? n + "F" : "選擇樓層"
                        );

                        option.value = n;
                        select.append(option);
                    });

                    select.value = item.floor;

                    select.onchange = () => {
                        item.floor = Number(select.value);
                        check();
                    };

                    row.append(
                        el("strong", item.file.name),
                        select,
                        el("p", item.error ||
                            "等待確認匯入"),
                        button("預覽", () => {
                            if (!item.error) {
                                preview("", item.file);
                            }
                        }),
                        button("移除", () => {
                            pending.splice(index, 1);
                            draw();
                        })
                    );

                    rows.append(row);
                });

                const submit = button(
                    "確認批量匯入",
                    () => save(
                        pending,
                        "確定更新所有選取的樓層平面圖？"
                    ),
                    "primary-button"
                );

                function check() {
                    const floors = pending.map(i => i.floor);

                    submit.disabled =
                        busy ||
                        !pending.length ||
                        pending.some(i => !i.floor || i.error) ||
                        new Set(floors).size !== floors.length;
                }

                right.append(rows, submit);

                check();

                if (pending.length && !pending[0].error) {
                    preview("", pending[0].file);
                } else {
                    preview("");
                }
            }

            function draw() {
                if (!root.isConnected) return;

                drawNav();
                right.replaceChildren();

                if (mode === "single") {
                    drawSingle();
                } else {
                    drawBatch();
                }
            }

            try {
                await db.ready;
                draw();

            } catch (error) {
                notify(
                    "平面圖資料庫載入失敗：" + error.message,
                    true
                );
            }

            const observer = new MutationObserver(() => {
                if (!root.isConnected) {
                    revision++;

                    if (previewURL) {
                        URL.revokeObjectURL(previewURL);
                    }

                    observer.disconnect();
                }
            });

            observer.observe(container, {
                childList: true
            });
        }
    };
})();

