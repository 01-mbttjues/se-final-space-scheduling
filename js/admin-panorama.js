(function () {
    "use strict";

    let activeViewer = null;
    let observer = null;

    function destroyViewer() {
        if (activeViewer) {
            try {
                activeViewer.destroy();
            } catch {}

            activeViewer = null;
        }
    }

    function node(tag, text, cls) {
        const el = document.createElement(tag);

        if (text !== undefined) {
            el.textContent = String(text);
        }

        if (cls) el.className = cls;

        return el;
    }

    function button(text, action, cls) {
        const el = node(
            "button",
            text,
            cls || "secondary-button"
        );

        el.type = "button";
        el.addEventListener("click", action);

        return el;
    }

    function resolvePath(value) {
        value = String(value || "").trim();

        if (/^data:image\/(?:jpeg|png|webp);base64,/i.test(value)) {
            return value;
        }

        if (/^https:\/\//i.test(value)) {
            return new URL(value).href;
        }

        if (/^images\/[^\s<>"'\\]+$/i.test(value) &&
            !value.includes("..")) {
            return new URL(
                "../" + value,
                document.baseURI
            ).href;
        }

        throw new Error("請輸入有效的照片路徑。");
    }

    window.NCNUPanorama = {
        render(container, options = {}) {
            const db = window.NCNUData;
            const auth = window.NCNUAuth;

            if (!auth.requireAdmin()) return;

            destroyViewer();

            if (observer) observer.disconnect();

            let floor = Number(options.floor) || 2;
            let roomId = "";
            let candidate = "";
            let verified = false;
            let revision = 0;

            container.replaceChildren();

            const root = node(
                "section",
                undefined,
                "panorama-manager"
            );

            const floors = node(
                "div",
                undefined,
                "panorama-floors"
            );

            const roomSelect = node("select");
            roomSelect.id = "panorama-room";

            const roomLabel = node(
                "label", "選擇教室"
            );

            roomLabel.htmlFor = roomSelect.id;

            const viewer = node(
                "div",
                undefined,
                "panorama-preview"
            );

            const path = node("input");
            path.type = "text";
            path.id = "panorama-path";
            path.placeholder =
                "images/panorama/room.jpg";

            const pathLabel = node(
                "label", "全景照片路徑"
            );

            pathLabel.htmlFor = path.id;

            const file = node("input");
            file.type = "file";
            file.id = "panorama-file";
            file.accept =
                "image/jpeg,image/png,image/webp";

            const fileLabel = node(
                "label", "上傳全景照片"
            );

            fileLabel.htmlFor = file.id;

            const status = node(
                "p", "", "panorama-status"
            );

            status.setAttribute("role", "status");

            const current = node(
                "p", "", "field-note"
            );

            function notify(text, error = false) {
                status.textContent = text;
                status.classList.toggle("error", error);
            }

            function placeholder(text) {
                destroyViewer();

                viewer.replaceChildren(
                    node("p", text, "panorama-empty")
                );
            }

            function preview(value) {
                const token = ++revision;

                verified = false;
                candidate = value;

                save.disabled = true;

                destroyViewer();
                viewer.replaceChildren();

                if (!value) {
                    placeholder("尚未設定全景照片");
                    return;
                }

                if (!window.pannellum) {
                    placeholder("全景瀏覽元件載入失敗");
                    notify("請確認網路連線。", true);
                    return;
                }

                try {
                    const url = resolvePath(value);

                    activeViewer = pannellum.viewer(
                        viewer,
                        {
                            type: "equirectangular",
                            panorama: url,
                            autoLoad: true,
                            showControls: true,
                            showZoomCtrl: true,
                            showFullscreenCtrl: true,
                            mouseZoom: true,
                            draggable: true,
                            hfov: 100,
                            minHfov: 40,
                            maxHfov: 120,
                            autoRotate: 0,
                            crossOrigin: "anonymous"
                        }
                    );

                    activeViewer.on("load", () => {
                        if (token !== revision ||
                            !root.isConnected) return;

                        verified = true;
                        save.disabled = false;

                        notify(
                            "全景照片載入成功，確認效果後即可儲存。"
                        );
                    });

                    activeViewer.on("error", () => {
                        if (token !== revision) return;

                        verified = false;
                        save.disabled = true;

                        notify(
                            "照片載入失敗，請檢查路徑、格式或跨來源權限。",
                            true
                        );
                    });

                } catch (error) {
                    placeholder("無法預覽全景照片");
                    notify(error.message, true);
                }
            }

            function loadRoom() {
                revision++;
                roomId = roomSelect.value;

                const room = db.get(roomId);

                candidate = room?.panorama || "";
                verified = false;

                file.value = "";

                path.value = candidate.startsWith("data:")
                    ? ""
                    : candidate;

                current.textContent = !room
                    ? "此樓層尚無教室。"
                    : candidate
                        ? "目前已設定全景照片。"
                        : "目前尚未設定全景照片。";

                path.disabled = !room;
                file.disabled = !room;
                previewButton.disabled = !room;
                remove.disabled = !room || !candidate;
                save.disabled = true;

                notify("");

                preview(candidate);
            }

            function loadFloor() {
                floors.replaceChildren();

                [1, 2, 3, 4, 5].forEach(n => {
                    floors.append(button(
                        n + "F",
                        () => {
                            floor = n;
                            loadFloor();

            if (options.roomId &&
                [...roomSelect.options].some(option =>
                    option.value === String(options.roomId)
                )) {

                roomSelect.value = String(options.roomId);
                loadRoom();
            }
                        },
                        floor === n
                            ? "primary-button"
                            : "secondary-button"
                    ));
                });

                const rooms = db.list()
                    .filter(r => Number(r.floor) === floor)
                    .sort((a, b) =>
                        String(a.name).localeCompare(
                            String(b.name),
                            "zh-Hant",
                            { numeric: true }
                        )
                    );

                roomSelect.replaceChildren();

                rooms.forEach(room => {
                    const option = node(
                        "option",
                        room.name || "未命名教室"
                    );

                    // 內部保留唯一識別值
                    option.value = String(room.id);

                    roomSelect.append(option);
                });

                if (!rooms.length) {
                    const option = node(
                        "option",
                        "此樓層尚無教室"
                    );

                    option.value = "";
                    roomSelect.append(option);
                }

                roomSelect.disabled = !rooms.length;

                loadRoom();
            }

            const previewButton = button(
                "預覽照片",
                () => {
                    if (!roomId) return;

                    const value = path.value.trim();

                    if (!value) {
                        notify("請輸入照片路徑。", true);
                        return;
                    }

                    preview(value);
                }
            );

            const save = button(
                "儲存全景照片",
                () => {
                    if (!roomId ||
                        !candidate ||
                        !verified) return;

                    try {
                        db.updatePanorama(
                            roomId, candidate
                        );

                        current.textContent =
                            "目前已設定全景照片。";

                        remove.disabled = false;
                        save.disabled = true;

                        notify(
                            "全景照片已儲存，前台資料已更新。"
                        );

                    } catch (error) {
                        notify(
                            "儲存失敗：" + error.message,
                            true
                        );
                    }
                },
                "primary-button"
            );

            const remove = button(
                "刪除全景照片",
                () => {
                    if (!roomId) return;

                    if (!confirm(
                        "確定刪除此教室的全景照片？"
                    )) return;

                    try {
                        db.updatePanorama(roomId, "");

                        loadRoom();

                        notify("全景照片已移除。");

                    } catch (error) {
                        notify(error.message, true);
                    }
                },
                "danger-button"
            );

            path.addEventListener("input", () => {
                revision++;
                verified = false;
                save.disabled = true;
            });

            roomSelect.addEventListener(
                "change", loadRoom
            );

            file.addEventListener("change", async () => {
                const selected = file.files[0];

                if (!selected || !roomId) return;

                const token = ++revision;
                const target = roomId;

                verified = false;
                save.disabled = true;

                if (![
                    "image/jpeg",
                    "image/png",
                    "image/webp"
                ].includes(selected.type)) {
                    notify(
                        "僅支援 JPG、PNG、WebP。",
                        true
                    );
                    return;
                }

                if (selected.size > 1024 * 1024) {
                    notify(
                        "本機模擬資料庫僅支援1MB以下照片，" +
                        "大型全景照片請使用專案路徑。",
                        true
                    );
                    return;
                }

                try {
                    const data = await new Promise(
                        (resolve, reject) => {
                            const reader = new FileReader();

                            reader.onload = () =>
                                resolve(reader.result);

                            reader.onerror = reject;

                            reader.readAsDataURL(selected);
                        }
                    );

                    const img = new Image();

                    await new Promise((resolve, reject) => {
                        img.onload = resolve;
                        img.onerror = reject;
                        img.src = data;
                    });

                    if (token !== revision ||
                        target !== roomId ||
                        !root.isConnected) return;

                    if (Math.abs(
                        img.naturalWidth /
                        img.naturalHeight - 2
                    ) > 0.05) {
                        throw new Error(
                            "請使用寬高比例約2:1的等距柱狀全景照片。"
                        );
                    }

                    path.value = "";
                    preview(data);

                } catch (error) {
                    if (token !== revision) return;

                    notify(
                        error.message || "照片讀取失敗。",
                        true
                    );
                }
            });

            const controls = node(
                "div",
                undefined,
                "panorama-actions"
            );

            controls.append(
                previewButton,
                save,
                remove
            );

            const editor = node(
                "div",
                undefined,
                "panorama-editor"
            );

            editor.append(
                node("h2", "照片設定"),
                current,
                pathLabel,
                path,
                fileLabel,
                file,
                node(
                    "p",
                    "建議使用2:1等距柱狀全景照片。" +
                    "大型照片請放入images/panorama資料夾。",
                    "field-note"
                ),
                controls,
                status
            );

            const layout = node(
                "div",
                undefined,
                "panorama-layout"
            );

            layout.append(viewer, editor);

            if (options.linked) {

                root.classList.add("linked-panorama");

                floors.hidden = true;
                roomLabel.hidden = true;
                roomSelect.hidden = true;

                // 路徑輸入收合為進階設定
                const advanced = node(
                    "details", undefined, "ux-advanced"
                );

                advanced.append(
                    node("summary", "進階：照片路徑"),
                    pathLabel,
                    path,
                    previewButton
                );

                editor.append(advanced);

                const heading = editor.querySelector("h2");

                if (heading) heading.remove();
            }

            root.append(
                floors,
                roomLabel,
                roomSelect,
                layout
            );

            container.append(root);

            observer = new MutationObserver(() => {
                if (!root.isConnected) {
                    revision++;
                    destroyViewer();
                    observer.disconnect();
                }
            });

            observer.observe(document.body, {
                childList: true,
                subtree: true
            });

            loadFloor();

            if (options.roomId &&
                [...roomSelect.options].some(option =>
                    option.value === String(options.roomId)
                )) {

                roomSelect.value = String(options.roomId);
                loadRoom();
            }
        }
    };
    window.NCNUSinglePanorama = {
        render: window.NCNUPanorama.render
    };

})();

