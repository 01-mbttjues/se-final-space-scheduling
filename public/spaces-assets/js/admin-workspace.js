(function () {
    "use strict";

    const auth = window.NCNUAuth;
    const db = window.NCNUData;
    const plans = window.NCNUFloorplans;
    const positions = window.NCNUPosition;

    if (!auth.requireAdmin()) return;

    const content = document.getElementById("admin-content");
    const message = document.getElementById("admin-message");
    const nav = document.getElementById("admin-nav");

    const user = auth.currentUser();

    document.getElementById("admin-name").textContent =
        user.name || user.account;

    const NS = "http://www.w3.org/2000/svg";

    // ======================================
    // 共用介面工具
    // ======================================

    function el(tag, text, cls) {
        const node = document.createElement(tag);

        if (text !== undefined) {
            node.textContent = String(text);
        }

        if (cls) node.className = cls;

        return node;
    }

    function button(text, action, cls = "secondary-button") {
        const node = el("button", text, cls);

        node.type = "button";
        node.addEventListener("click", action);

        return node;
    }

    function svg(tag, attrs = {}) {
        const node = document.createElementNS(NS, tag);

        Object.entries(attrs).forEach(([key, value]) => {
            node.setAttribute(key, value);
        });

        return node;
    }

    function notify(text, error = false) {
        message.textContent = text;
        message.hidden = !text;
        message.classList.toggle("error", error);
    }

    let currentPage = "";
    let disposePage = null;
    let canLeavePage = null;
    let pageRevision = 0;

    function canLeave() {
        return !canLeavePage || canLeavePage();
    }

    function clearPage() {

        if (disposePage) disposePage();

        disposePage = null;
        canLeavePage = null;

        content.replaceChildren();
        notify("");
    }

    // ======================================
    // 空間管理工作區
    // ======================================

    async function renderSpaces(token) {

        content.append(el("p", "正在載入空間資料..."));

        await plans.ready;

        if (token !== pageRevision) return;

        content.replaceChildren();

        const state = {
            floor: 2,
            roomId: "",
            creating: false,
            zoom: 1,
            x: 0,
            y: 0,
            dirty: false,
            loaded: false,
            gesture: null,
            loadToken: 0
        };

        const controller = new AbortController();
        const signal = controller.signal;

        const root = el("div", undefined, "space-workspace");
        const left = el("section", undefined, "space-left");
        const right = el("aside", undefined, "space-right");

        root.append(left, right);
        content.append(root);

        // 左側：樓層工具列

        const floorTabs = el("div", undefined, "floor-tabs");

        const search = el("input");
        search.type = "search";
        search.placeholder = "搜尋本樓層教室";
        search.setAttribute("aria-label", "搜尋教室");

        const tools = el("div", undefined, "space-tools");

        tools.append(
            search,
            button("+ 新增教室", createRoom, "primary-button")
        );

        const viewport = el("div", undefined, "map-viewport");
        const stage = el("div", undefined, "map-stage");

        const image = el("img");
        image.alt = "樓層平面圖";
        image.draggable = false;

        const overlay = svg("svg", {
            preserveAspectRatio: "none"
        });

        overlay.classList.add("map-overlay");

        stage.append(image, overlay);

        const empty = el(
            "p",
            "尚未提供平面圖",
            "map-empty"
        );

        viewport.append(stage, empty);

        const zoomLabel = el("span", "100%");
        const mapTools = el("div", undefined, "map-tools");

        mapTools.append(
            button("-", () => changeZoom(-0.2)),
            zoomLabel,
            button("+", () => changeZoom(0.2)),
            button("重設", resetZoom),
            el("span", "左鍵選擇・右鍵管理熱區", "map-hint")
        );

        // 保留沒有熱區的教室選擇方式

        const roomBrowser = el(
            "details", undefined, "room-browser"
        );

        const listSummary = el("summary", "本樓層教室");

        const roomList = el(
            "div", undefined, "room-list"
        );

        roomBrowser.append(listSummary, roomList);

        left.append(
            floorTabs,
            tools,
            viewport,
            mapTools,
            roomBrowser
        );

        // 右側：目前選取的教室

        const heading = el("div", undefined, "room-heading");
        const editor = el("div", undefined, "room-editor");

        right.append(heading, editor);

        const menu = el("div", undefined, "context-menu");
        menu.hidden = true;

        root.append(menu);

        let longPress = null;
        let suppressClick = false;

        function stopLongPress() {
            clearTimeout(longPress);
            longPress = null;
        }

        function closeMenu() {
            menu.hidden = true;
        }

        function confirmDiscard() {

            if (!state.dirty) return true;

            return confirm(
                "尚有未儲存的變更，確定放棄？"
            );
        }

        canLeavePage = confirmDiscard;

        function rooms() {
            return db.list()
                .filter(room => Number(room.floor) === state.floor)
                .sort((a, b) =>
                    String(a.name).localeCompare(
                        String(b.name),
                        "zh-Hant",
                        { numeric: true }
                    )
                );
        }

        function selectedRoom() {
            return db.get(state.roomId);
        }

        function activeRegions() {
            return positions.getRegions(state.floor);
        }

        function enabled(id) {
            const data = activeRegions();

            return Boolean(data?.regions.some(region =>
                String(region.roomId) === String(id)
            ));
        }

        function roomStatus(room) {

            if (enabled(room.id)) {
                return "熱區已啟用";
            }

            if (positions.originalRegion(room)) {
                return "熱區已停用";
            }

            return "尚無熱區";
        }

        // ======================================
        // 平面圖縮放及移動
        // ======================================

        function transform() {

            stage.style.transform =
                `translate(${state.x}px, ${state.y}px) scale(${state.zoom})`;

            zoomLabel.textContent =
                Math.round(state.zoom * 100) + "%";
        }

        function changeZoom(delta) {
            state.zoom = Math.max(
                0.5,
                Math.min(5, state.zoom + delta)
            );

            transform();
        }

        function resetZoom() {

            state.zoom = 1;
            state.x = 0;
            state.y = 0;

            transform();
        }

        function fit() {

            if (!state.loaded ||
                !image.naturalWidth ||
                !image.naturalHeight) return;

            const ratio =
                image.naturalWidth / image.naturalHeight;

            const width = Math.min(
                viewport.clientWidth,
                viewport.clientHeight * ratio
            );

            stage.style.width = width + "px";
            stage.style.height = width / ratio + "px";
        }

        function drawRegions() {

            overlay.replaceChildren();

            const data = activeRegions();

            if (!data) return;

            overlay.setAttribute("viewBox", data.viewBox);

            const active = new Map(
                data.regions.map(region => [
                    String(region.roomId),
                    region
                ])
            );

            rooms().forEach(room => {

                const id = String(room.id);

                const region =
                    active.get(id) ||
                    positions.originalRegion(room);

                if (!region?.d) return;

                const path = svg("path", {
                    d: region.d,
                    "data-room-id": id,
                    "vector-effect": "non-scaling-stroke",
                    tabindex: "0",
                    role: "button",
                    "aria-label": room.name
                });

                path.classList.add(
                    active.has(id)
                        ? "region-enabled"
                        : "region-disabled"
                );

                if (state.roomId === id) {
                    path.classList.add("region-selected");
                }

                const title = svg("title");

                title.textContent =
                    room.name + "｜" + roomStatus(room);

                path.append(title);

                path.addEventListener("keydown", event => {

                    if (event.key === "Enter" ||
                        event.key === " ") {

                        event.preventDefault();
                        selectRoom(id);
                    }

                    if (event.key === "ContextMenu" ||
                        (event.shiftKey && event.key === "F10")) {

                        event.preventDefault();

                        const rect = path.getBoundingClientRect();

                        showMenu(id, rect.left, rect.bottom);
                    }
                });

                overlay.append(path);
            });
        }

        // ======================================
        // 教室搜尋
        // ======================================

        function drawList() {

            const keyword = search.value
                .trim()
                .toLowerCase();

            const filtered = rooms().filter(room =>
                (room.name + " " + room.id)
                    .toLowerCase()
                    .includes(keyword)
            );

            listSummary.textContent =
                "本樓層教室（" + filtered.length + "）";

            roomList.replaceChildren();

            filtered.forEach(room => {

                const item = button(
                    room.name,
                    () => selectRoom(room.id),
                    "room-list-button"
                );

                item.append(
                    el("small", roomStatus(room))
                );

                item.classList.toggle(
                    "active",
                    String(room.id) === state.roomId
                );

                item.addEventListener("contextmenu", event => {

                    event.preventDefault();

                    showMenu(
                        room.id,
                        event.clientX,
                        event.clientY
                    );
                });

                roomList.append(item);
            });

            if (!filtered.length) {
                roomList.append(
                    el("p", "沒有符合條件的教室。")
                );
            }

            if (keyword) roomBrowser.open = true;
        }

        search.addEventListener("input", drawList);

        // ======================================
        // 樓層切換
        // ======================================

        function loadFloor(number, force = false) {

            if (!force &&
                !confirmDiscard()) return;

            closeMenu();

            state.floor = Number(number);
            state.roomId = "";
            state.creating = false;
            state.dirty = false;
            state.loaded = false;

            search.value = "";

            resetZoom();

            floorTabs.querySelectorAll("button")
                .forEach(item => {

                    const selected =
                        Number(item.dataset.floor) === state.floor;

                    item.classList.toggle("active", selected);

                    item.setAttribute(
                        "aria-pressed",
                        String(selected)
                    );
                });

            const plan = plans.get(state.floor);
            const token = ++state.loadToken;

            stage.hidden = true;
            empty.hidden = false;

            overlay.replaceChildren();

            empty.textContent = plan.image
                ? "正在載入平面圖..."
                : "此樓層尚未提供平面圖";

            image.onload = () => {

                if (token !== state.loadToken) return;

                state.loaded = true;
                stage.hidden = false;
                empty.hidden = true;

                fit();
                drawRegions();
            };

            image.onerror = () => {

                if (token !== state.loadToken) return;

                state.loaded = false;
                stage.hidden = true;
                empty.hidden = false;

                empty.textContent = "平面圖載入失敗";
            };

            if (plan.image) {

                image.src = plan.custom
                    ? plan.image
                    : "../" + plan.image;

            } else {

                image.removeAttribute("src");
            }

            drawList();
            renderEditor();
            notify("");
        }

        [1, 2, 3, 4, 5].forEach(number => {

            const item = button(
                number + "F",
                () => {

                    if (state.floor !== number) {
                        loadFloor(number);
                    }
                },
                "floor-tab"
            );

            item.dataset.floor = number;

            floorTabs.append(item);
        });

        // ======================================
        // 統一教室選擇狀態
        // ======================================

        function selectRoom(id) {

            id = String(id);

            const room = db.get(id);

            if (!room ||
                Number(room.floor) !== state.floor) {
                return false;
            }

            if (state.roomId === id &&
                !state.creating) {
                return true;
            }

            if (!confirmDiscard()) return false;

            closeMenu();

            state.roomId = id;
            state.creating = false;
            state.dirty = false;

            drawRegions();
            drawList();
            renderEditor();

            notify("");

            return true;
        }

        function createRoom() {

            if (!confirmDiscard()) return;

            state.roomId = "";
            state.creating = true;
            state.dirty = false;

            drawRegions();
            drawList();
            renderEditor();

            editor.querySelector("input")?.focus();
        }

        // ======================================
        // 教室資料編輯
        // ======================================

        function renderEditor() {

            heading.replaceChildren();

            // 先清除舊照片預覽容器
            editor.querySelectorAll(".pano-mount")
                .forEach(node => node.replaceChildren());

            editor.replaceChildren();

            const room = selectedRoom();

            if (!room && !state.creating) {

                heading.append(
                    el("h2", "空間管理")
                );

                const blank = el(
                    "div", undefined, "editor-empty"
                );

                blank.append(
                    el("strong", "尚未選擇教室"),
                    el("p", "請點擊左側平面圖或教室清單。")
                );

                editor.append(blank);

                return;
            }

            heading.append(
                el(
                    "h2",
                    state.creating
                        ? "新增教室"
                        : room.name
                ),
                el(
                    "p",
                    state.floor + "F" +
                    (room ? " · " + roomStatus(room) : "")
                )
            );

            const panels = [];

            function panel(title, render, expanded = false) {

                const details = el(
                    "details", undefined, "editor-panel"
                );

                const summary = el("summary", title);
                const body = el("div", undefined, "panel-content");

                let initialized = false;

                function init() {

                    if (initialized) return;

                    render(body);
                    initialized = true;
                }

                details.append(summary, body);
                editor.append(details);

                panels.push(details);

                details.addEventListener("toggle", () => {

                    if (details.open) {

                        // 不銷毀其他面板的輸入內容
                        panels.forEach(other => {

                            if (other !== details) {
                                other.open = false;
                            }
                        });

                        init();
                    }
                });

                details.open = expanded;

                if (expanded) init();

                return details;
            }

            panel("基本資料", body => {

                const form = el("form", undefined, "room-form-v3");
                const fields = {};

                function field(key, label, value, type = "text") {

                    const wrapper = el("label", undefined, "room-field");

                    const input = el(
                        type === "textarea"
                            ? "textarea"
                            : "input"
                    );

                    if (type === "textarea") {
                        input.rows = key === "description" ? 5 : 3;
                    } else {
                        input.type = type;
                    }

                    input.value = value ?? "";

                    input.addEventListener("input", () => {
                        state.dirty = true;
                    });

                    wrapper.append(
                        el("span", label),
                        input
                    );

                    form.append(wrapper);
                    fields[key] = input;

                    return input;
                }

                const id = field(
                    "id",
                    "教室編號",
                    room?.id || ""
                );
                id.required = true;
                id.maxLength = 30;
                id.pattern = "[一-鿿a-zA-Z0-9\\x2d]+";

                field(
                    "name",
                    "教室名稱",
                    room?.name || ""
                ).required = true;

                field(
                    "type",
                    "空間類型",
                    room?.type || ""
                ).required = true;

                const capacity = field(
                    "capacity",
                    "容納人數",
                    Number.isInteger(room?.capacity)
                        ? room.capacity
                        : "",
                    "number"
                );

                capacity.min = "1";
                capacity.step = "1";
                capacity.required = false;
                capacity.placeholder = "未知時留空";

                const bookingLabel = el("label", undefined, "room-field");
                const bookingEnabled = el("input");
                bookingEnabled.type = "checkbox";
                bookingEnabled.checked = Boolean(room?.bookingEnabled);
                bookingEnabled.addEventListener("change", () => {
                    state.dirty = true;
                });
                bookingLabel.append(
                    el("span", "納入預約／排課（僅限教室，需具有效容量）"),
                    bookingEnabled
                );
                form.append(bookingLabel);
                fields.bookingEnabled = bookingEnabled;

                field(
                    "equipment",
                    "教室設備",
                    (room?.equipment || []).join("、"),
                    "textarea"
                );

                field(
                    "description",
                    "空間介紹",
                    room?.description || "",
                    "textarea"
                );

                const actions = el(
                    "div", undefined, "save-bar"
                );

                const save = el(
                    "button",
                    "儲存資料",
                    "primary-button"
                );

                save.type = "submit";

                actions.append(save);

                actions.append(
                    button("取消", () => {

                        if (!confirmDiscard()) return;

                        state.dirty = false;
                        state.creating = false;

                        renderEditor();
                    })
                );

                form.append(actions);

                form.addEventListener("submit", event => {

                    event.preventDefault();

                    const data = {
                        id: fields.id.value.trim(),
                        floor: state.floor
                    };

                    Object.entries(fields).forEach(([key, input]) => {
                        data[key] = input.type === "checkbox"
                            ? input.checked
                            : input.value;
                    });

                    save.disabled = true;

                    try {

                        if (state.creating) {

                            db.create(data);

                        } else {

                            db.update(room.id, data);
                        }

                        state.roomId = String(data.id);
                        state.creating = false;
                        state.dirty = false;

                        drawRegions();
                        drawList();
                        renderEditor();

                        notify("教室資料已儲存。");

                    } catch (error) {

                        notify(error.message, true);
                        save.disabled = false;
                    }
                });

                body.append(form);

            }, true);

            if (!room) return;

            // 一般照片

            panel("一般照片", body => {

                const gallery = el(
                    "div", undefined, "photo-gallery"
                );

                (room.photos || []).forEach(path => {

                    const photo = el("img");

                    photo.alt = room.name;
                    photo.loading = "lazy";

                    photo.src = String(path).startsWith("images/")
                        ? "/spaces-assets/" + path
                        : String(path).startsWith("spaces-assets/")
                            ? "/" + path
                        : path;

                    photo.addEventListener("error", () => {

                        photo.replaceWith(
                            el("p", "照片無法載入")
                        );
                    });

                    gallery.append(photo);
                });

                if (!gallery.children.length) {
                    gallery.append(el("p", "尚未設定一般照片"));
                }

                body.append(gallery);

                if (typeof db.updatePhotos === "function") {

                    const input = el("textarea");

                    input.rows = 4;
                    input.value = (room.photos || []).join("\n");

                    input.setAttribute(
                        "aria-label",
                        "一般照片路徑"
                    );

                    input.addEventListener("input", () => {
                        state.dirty = true;
                    });

                    body.append(
                        el("p", "每行輸入一個照片路徑。"),
                        input,
                        button("儲存照片", () => {

                            if (!confirmDiscard()) return;

                            try {

                                db.updatePhotos(room.id, input.value);

                                state.dirty = false;

                                renderEditor();

                                notify("一般照片已更新。");

                            } catch (error) {
                                notify(error.message, true);
                            }

                        }, "primary-button")
                    );

                } else {

                    body.append(
                        el(
                            "p",
                            "一般照片可在教室資料批量匯入中更新。",
                            "field-note"
                        )
                    );
                }
            });

            // 全景照片：重用原有模組

            panel("360° 全景照片", body => {

                const mount = el(
                    "div", undefined, "pano-mount"
                );

                body.append(mount);

                window.NCNUSinglePanorama.render(
                    mount,
                    {
                        floor: state.floor,
                        roomId: state.roomId,
                        linked: true
                    }
                );

                // 相容舊版全景照片模組
                const floorButton = Array.from(
                    mount.querySelectorAll(".panorama-floors button")
                ).find(item =>
                    item.textContent.trim() === state.floor + "F"
                );

                if (floorButton) floorButton.click();

                const select = mount.querySelector("#panorama-room");

                if (select) {

                    select.value = state.roomId;

                    if (select.value !== state.roomId) {

                        mount.replaceChildren(
                            el("p", "全景照片教室同步失敗。")
                        );

                        return;
                    }

                    select.dispatchEvent(
                        new Event("change")
                    );
                }

                mount.addEventListener("input", () => {
                    state.dirty = true;
                });

                mount.addEventListener("change", event => {

                    if (event.target !== select) {
                        state.dirty = true;
                    }
                });

                mount.classList.add("linked-panorama");
            });

            // 將危險操作與一般編輯分離

            const more = el(
                "details", undefined, "room-more"
            );

            more.append(
                el("summary", "更多操作"),
                button("管理熱區", event => {

                    const rect = event.target.getBoundingClientRect();

                    showMenu(
                        room.id,
                        rect.left,
                        rect.bottom
                    );
                }),
                button("刪除教室", () => {

                    if (!confirmDiscard()) return;

                    if (!confirm(
                        "確定刪除「" + room.name +
                        "」？此操作會移除教室資料。"
                    )) return;

                    try {

                        db.remove(room.id);

                        state.roomId = "";
                        state.dirty = false;

                        drawRegions();
                        drawList();
                        renderEditor();

                        notify("教室已刪除。");

                    } catch (error) {

                        notify(error.message, true);
                    }

                }, "danger-button")
            );

            editor.append(more);
        }

        // ======================================
        // 右鍵熱區管理
        // ======================================

        function showMenu(id, x, y) {

            if (!selectRoom(id)) return;

            const room = db.get(id);

            if (!room) return;

            const active = enabled(id);
            const original = positions.originalRegion(room);

            menu.replaceChildren(
                el("strong", room.name)
            );

            if (active || original) {

                menu.append(
                    button(
                        active
                            ? "停用熱區"
                            : "啟用熱區",
                        () => {

                            closeMenu();

                            if (!confirm(
                                "確定" +
                                (active ? "停用" : "啟用") +
                                "此教室熱區？"
                            )) return;

                            try {

                                db.savePosition(room.id, {
                                    mode: active
                                        ? "remove"
                                        : "restore"
                                });

                                drawRegions();
                                drawList();

                                // 保留正在編輯的表單
                                const meta = heading.querySelector("p");

                                if (meta) {
                                    meta.textContent =
                                        state.floor + "F · " +
                                        roomStatus(room);
                                }

                                notify("熱區狀態已更新。");

                            } catch (error) {
                                notify(error.message, true);
                            }
                        },
                        active
                            ? "danger-button"
                            : "primary-button"
                    )
                );

            } else {

                menu.append(
                    el("p", "此教室沒有可啟用的預設熱區。")
                );
            }

            menu.hidden = false;

            menu.style.left = Math.max(
                8,
                Math.min(
                    x,
                    innerWidth - menu.offsetWidth - 8
                )
            ) + "px";

            menu.style.top = Math.max(
                8,
                Math.min(
                    y,
                    innerHeight - menu.offsetHeight - 8
                )
            ) + "px";
        }

        viewport.addEventListener("contextmenu", event => {

            event.preventDefault();

            const target = event.target.closest("[data-room-id]");

            if (target) {

                showMenu(
                    target.dataset.roomId,
                    event.clientX,
                    event.clientY
                );

            } else {

                closeMenu();
            }
        });

        viewport.addEventListener("wheel", event => {

            if (!state.loaded) return;

            event.preventDefault();

            changeZoom(
                event.deltaY < 0 ? 0.15 : -0.15
            );

        }, { passive: false });

        viewport.addEventListener("pointerdown", event => {

            if (!state.loaded ||
                event.button === 2) return;

            const target = event.target.closest("[data-room-id]");

            state.gesture = {
                id: event.pointerId,
                roomId: event.button === 0
                    ? target?.dataset.roomId
                    : "",
                startX: event.clientX,
                startY: event.clientY,
                x: state.x,
                y: state.y,
                moved: false
            };

            suppressClick = false;

            if (event.pointerType === "touch" && target) {

                stopLongPress();

                longPress = setTimeout(() => {

                    if (!state.gesture ||
                        state.gesture.moved) return;

                    suppressClick = true;

                    showMenu(
                        target.dataset.roomId,
                        event.clientX,
                        event.clientY
                    );

                }, 600);
            }

            viewport.setPointerCapture(event.pointerId);
        });

        viewport.addEventListener("pointermove", event => {

            const gesture = state.gesture;

            if (!gesture ||
                gesture.id !== event.pointerId) return;

            const dx = event.clientX - gesture.startX;
            const dy = event.clientY - gesture.startY;

            if (Math.hypot(dx, dy) > 7) {

                gesture.moved = true;
                stopLongPress();
            }

            if (gesture.moved) {

                state.x = gesture.x + dx;
                state.y = gesture.y + dy;

                transform();
            }
        });

        viewport.addEventListener("pointerup", event => {

            const gesture = state.gesture;

            if (!gesture ||
                gesture.id !== event.pointerId) return;

            state.gesture = null;

            stopLongPress();

            if (!suppressClick &&
                !gesture.moved &&
                gesture.roomId) {

                selectRoom(gesture.roomId);
            }
        });

        viewport.addEventListener("pointercancel", () => {

            stopLongPress();
            state.gesture = null;
        });

        document.addEventListener("pointerdown", event => {

            if (!menu.contains(event.target)) {
                closeMenu();
            }

        }, { signal });

        document.addEventListener("keydown", event => {

            if (event.key === "Escape") closeMenu();

        }, { signal });

        window.addEventListener("resize", closeMenu, { signal });

        window.addEventListener("ncnu:rooms-updated", () => {

            drawRegions();
            drawList();

        }, { signal });

        const resize = new ResizeObserver(fit);

        resize.observe(viewport);

        disposePage = () => {

            editor.querySelectorAll(".pano-mount")
                .forEach(node => node.replaceChildren());

            controller.abort();
            resize.disconnect();

            stopLongPress();
            closeMenu();

            state.loadToken++;
        };

        loadFloor(2, true);
    }

    // ======================================
    // 批量匯入
    // ======================================

    function renderBatch() {

        const root = el("section", undefined, "batch-workspace");
        const tools = el("div", undefined, "module-tabs");
        const body = el("div");

        root.append(tools, body);
        content.append(root);

        let active = "";

        const tabs = [
            {
                id: "data",
                name: "教室資料",
                render: target => window.NCNUImport.render(target)
            },
            {
                id: "panorama",
                name: "全景照片",
                render: target => window.NCNUPanoramaBatch.render(target)
            }
        ];

        canLeavePage = () => confirm(
            "確定離開批量匯入？尚未確認儲存的資料可能遺失。"
        );

        function open(tab) {

            if (active === tab.id) return;

            if (active && !canLeavePage()) return;

            active = tab.id;

            tools.querySelectorAll("button").forEach(item => {

                item.classList.toggle(
                    "active",
                    item.dataset.id === active
                );
            });

            body.replaceChildren();

            tab.render(body);
        }

        tabs.forEach(tab => {

            const item = button(
                tab.name,
                () => open(tab),
                "module-tab"
            );

            item.dataset.id = tab.id;

            tools.append(item);
        });

        open(tabs[0]);
    }

    // ======================================
    // 操作紀錄
    // ======================================

    async function renderLogs(token) {

        const logs = [
            ...db.logs(),
            ...await plans.logs()
        ].sort((a, b) =>
            new Date(b.time) - new Date(a.time)
        );

        if (token !== pageRevision) return;

        const search = el("input");

        search.type = "search";
        search.placeholder = "搜尋操作人員、項目或教室";

        const count = el("span");
        const tools = el("div", undefined, "log-tools");

        tools.append(search, count);

        const wrap = el("div", undefined, "table-wrapper");
        const table = el("table");
        const head = el("thead");
        const body = el("tbody");
        const row = el("tr");

        [
            "操作時間",
            "操作人員",
            "操作項目",
            "管理對象",
            "結果"
        ].forEach(text => {

            row.append(el("th", text));
        });

        head.append(row);
        table.append(head, body);
        wrap.append(table);

        content.append(tools, wrap);

        function draw() {

            const keyword = search.value.toLowerCase().trim();

            const rows = logs.filter(log =>
                [
                    log.operator,
                    log.action,
                    log.roomId,
                    log.result
                ].join(" ").toLowerCase().includes(keyword)
            );

            count.textContent = "共 " + rows.length + " 筆";

            body.replaceChildren();

            rows.forEach(log => {

                const tr = el("tr");

                [
                    new Date(log.time).toLocaleString("zh-TW"),
                    log.operator,
                    log.action,
                    log.roomId,
                    log.result
                ].forEach(text => {

                    tr.append(el("td", text ?? ""));
                });

                body.append(tr);
            });

            if (!rows.length) {

                const tr = el("tr");
                const td = el("td", "尚無符合條件的操作紀錄");

                td.colSpan = 5;

                tr.append(td);
                body.append(tr);
            }
        }

        search.addEventListener("input", draw);

        draw();
    }

    // ======================================
    // 頁面路由
    // ======================================

    async function openPage(page) {

        if (!auth.requireAdmin()) return;

        if (page === currentPage) return;

        if (!canLeave()) return;

        clearPage();

        currentPage = page;

        const token = ++pageRevision;

        nav.querySelectorAll("button").forEach(item => {

            const selected = item.dataset.page === page;

            item.classList.toggle("active", selected);

            if (selected) {

                item.setAttribute("aria-current", "page");

            } else {

                item.removeAttribute("aria-current");
            }
        });

        try {

            if (page === "unified") {

                await renderSpaces(token);

            } else if (page === "batch") {

                renderBatch();

            } else if (page === "floorplan") {

                canLeavePage = () => confirm(
                    "確定離開平面圖管理？未儲存的圖片可能遺失。"
                );

                await window.NCNUFloorplanAdmin.render(content);

            } else if (page === "logs") {

                await renderLogs(token);
            }

        } catch (error) {

            if (token !== pageRevision) return;

            notify(error.message, true);

            content.append(
                button("重新載入", () => {
                    currentPage = "";
                    openPage(page);
                })
            );
        }
    }

    nav.querySelectorAll("[data-page]").forEach(item => {

        item.addEventListener("click", () => {
            openPage(item.dataset.page);
        });
    });

    document.getElementById("logout-button")
        .addEventListener("click", () => {

            if (!canLeave()) return;

            auth.logout();

            auth.logout();
        });

    document.getElementById("front-link")
        .addEventListener("click", event => {

            if (!canLeave()) event.preventDefault();
        });

    openPage("unified");

})();
