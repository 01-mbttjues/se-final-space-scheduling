(function () {
    "use strict";

    const NS = "http://www.w3.org/2000/svg";

    function initialize() {

        const viewer = document.querySelector(".floor-viewer");

        if (!viewer) return false;
        if (viewer.dataset.hotspotReady) return true;

        const canvas = viewer.querySelector(".floor-viewer-canvas");
        const image = viewer.querySelector(".floor-viewer-image");
        const toolbar = viewer.querySelector(".floor-viewer-toolbar");

        if (!canvas || !image || !toolbar) return false;

        viewer.dataset.hotspotReady = "true";

        const layout = document.createElement("div");
        layout.className = "room-viewer-layout";

        canvas.before(layout);
        layout.appendChild(canvas);

        const sidebar = document.createElement("aside");
        sidebar.className = "room-viewer-sidebar";
        sidebar.setAttribute("aria-label", "教室完整資訊");

        layout.appendChild(sidebar);

        const layer = document.createElementNS(NS, "svg");
        layer.classList.add("room-hotspot-layer");

        canvas.appendChild(layer);

        const mobile = document.createElement("div");
        mobile.className = "room-hotspot-mobile";
        mobile.hidden = true;

        const message = document.createElement("span");
        const dismiss = document.createElement("button");

        dismiss.textContent = "關閉";
        dismiss.type = "button";
        dismiss.onclick = () => mobile.hidden = true;

        mobile.append(message, dismiss);
        toolbar.before(mobile);

        const touchMode = matchMedia(
            "(max-width: 768px), (pointer: coarse)"
        );

        let activeFloor = null;
        let gesture = null;
        const pointers = new Set();

        function add(parent, tag, text, className) {
            const node = document.createElement(tag);
            node.textContent = text || "";
            if (className) node.className = className;
            parent.appendChild(node);
            return node;
        }

                function getRoom(region) {

            const id = String(
                (window.NCNU_ROOM_MAP || {})[region.id] || ""
            );
            const canonicalId = window.spaceCanonicalId
                ? window.spaceCanonicalId(id)
                : id;

            return (window.classroomData || []).find(room =>

                Number(room.floor) === activeFloor &&

                (
                    String(room.id) === canonicalId ||
                    room.hotspotId === region.id
                )
            );
        }




        function row(label, value) {
            const item = add(sidebar, "div", "", "room-viewer-row");
            add(item, "span", label);
            add(item, "strong", String(value ?? "尚未提供"));
        }

                let panoramaViewer = null;
        let displayedRoom = null;

        function clearPanorama() {
            if (panoramaViewer) {
                panoramaViewer.destroy();
                panoramaViewer = null;
            }
        }

        function preview(region) {

            const room = getRoom(region);

            if (displayedRoom === region.id &&
                sidebar.childElementCount > 0) return;

            displayedRoom = region.id;

            clearPanorama();
            sidebar.replaceChildren();
            sidebar.scrollTop = 0;

            // 手機版返回平面圖
            const back = add(
                sidebar, "button",
                "← 返回平面圖",
                "room-inline-back"
            );

            back.type = "button";

            back.onclick = function () {
                layout.classList.remove("room-info-open");
                requestAnimationFrame(syncPosition);
            };

            if (!room) {
                add(sidebar, "h2", "空間資訊");
                row("所在樓層", activeFloor + "F");
                row("熱區編號", region.id);
                add(sidebar, "p", "尚未建立空間資料。");
                return;
            }

            // 避免重複顯示教室編號
            const id = String(room.id);
            const name = String(room.name || "空間");

            const heading = name.startsWith(id)
                ? name
                : id + " " + name;

            add(sidebar, "h2", heading);

            add(
                sidebar, "p",
                "管理學院 · " + room.floor + "F",
                "room-inline-subtitle"
            );

            // 基本資訊
            add(sidebar, "h3", "基本資訊");

            row("空間編號", room.id);
            row("所在樓層", room.floor + "F");
            row("空間類型", room.type || "待確認");

            row(
                "容納人數",
                typeof room.capacity === "number"
                    ? room.capacity + " 人"
                    : room.capacity || "尚未提供"
            );

            // 空間介紹
            add(sidebar, "h3", "空間介紹");

            add(
                sidebar, "p",
                room.description || "尚未提供空間介紹。"
            );

            // 教室設備
            add(sidebar, "h3", "教室設備");

            if (Array.isArray(room.equipment) &&
                room.equipment.length) {

                const list = add(
                    sidebar, "ul", "",
                    "room-inline-equipment"
                );

                room.equipment.forEach(item => {
                    add(list, "li", String(item));
                });

            } else {
                add(
                    sidebar, "p",
                    "尚未提供設備資料",
                    "room-inline-empty"
                );
            }

            // 顯示全部教室照片
            add(sidebar, "h3", "實景照片");

            if (Array.isArray(room.photos) &&
                room.photos.length) {

                room.photos.forEach((source, index) => {

                    const photo = add(
                        sidebar, "img", "",
                        "room-inline-photo"
                    );

                    photo.src = source;
                    photo.alt = heading + " 實景照片 " + (index + 1);
                    photo.loading = "lazy";

                    photo.onerror = function () {
                        const text = document.createElement("p");
                        text.className = "room-inline-empty";
                        text.textContent = "照片暫時無法載入";
                        photo.replaceWith(text);
                    };
                });

            } else {
                add(
                    sidebar, "p",
                    "尚未提供實景照片",
                    "room-inline-empty"
                );
            }

            // 同一區塊內顯示 360 度環景
            add(sidebar, "h3", "360° 環景導覽");

            if (room.panorama) {

                const panorama = add(
                    sidebar, "div", "",
                    "room-inline-panorama"
                );

                const start = add(
                    panorama, "button",
                    "載入 360° 環景",
                    "room-inline-load"
                );

                start.type = "button";

                start.onclick = function () {

                    if (!window.pannellum) {
                        start.textContent = "環景元件尚未載入";
                        return;
                    }

                    start.remove();

                    panoramaViewer = window.pannellum.viewer(
                        panorama,
                        {
                            type: "equirectangular",
                            panorama: room.panorama,
                            autoLoad: true,
                            showControls: true,
                            showFullscreenCtrl: false,
                            mouseZoom: true,
                            hfov: 100
                        }
                    );
                };

            } else {
                add(
                    sidebar, "p",
                    "尚未提供環景影像",
                    "room-inline-empty"
                );
            }
        }

        // 點擊教室只更新目前區塊，不跳頁
        function selectRegion(region, path) {

            layer.querySelectorAll(".is-selected").forEach(node => {
                node.classList.remove("is-selected");
            });

            path.classList.add("is-selected");

            preview(region);

            if (touchMode.matches) {
                layout.classList.add("room-info-open");
                sidebar.scrollTop = 0;
            }
        }



        /* VIEWER-SEARCH-START */

        viewer.addEventListener("viewer-room-search", event => {

            const id = String(event.detail.id);

            const floor = Number(event.detail.floor);

            const mapping = window.NCNU_ROOM_MAP || {};

            const data =
                window.NCNUPosition.getRegions(floor);

            const region = data && data.regions.find(
                item => String(mapping[item.id]) === id
            );

            if (region) {

                const path = Array.from(
                    layer.querySelectorAll(".room-hotspot")
                ).find(node =>
                    node.dataset.hotspot === region.id
                );

                if (path) {

                    selectRegion(region, path);

                    return;
                }
            }

            // 無平面圖時，直接使用原有完整資訊函式
            const roomData = (window.classroomData || [])
                .find(item =>
                    String(item.id) === id &&
                    Number(item.floor) === floor
                );

            if (!roomData) return;

            activeFloor = floor;

            const temporaryId = "__search_room__";

            const map = window.NCNU_ROOM_MAP ||
                (window.NCNU_ROOM_MAP = {});

            map[temporaryId] = roomData.id;

            try {

                preview({ id: temporaryId });

                if (touchMode.matches) {
                    layout.classList.add("room-info-open");
                }

            } finally {

                delete map[temporaryId];
            }
        });

        /* VIEWER-SEARCH-END */
function currentFloor() {

            // FLOORPLAN-HOTSPOT-GUARD
            const selectedFloor = Number(image.dataset.floor);

            if (selectedFloor >= 1 && selectedFloor <= 5) {
                return selectedFloor;
            }

            const match = image.src.match(
                /floor([1-5])(?:-interactive)?\.svg(?:[?#].*)?$/i
            );

            return match ? Number(match[1]) : null;
        }

        // 依圖片實際顯示尺寸同步 SVG 熱區
                function syncPosition() {

            if (viewer.hidden) return;

            const canvasRect = canvas.getBoundingClientRect();
            const imageRect = image.getBoundingClientRect();

            const ratio = image.naturalWidth /
                (image.naturalHeight || 1);

            if (!ratio || !imageRect.width ||
                !imageRect.height) return;

            const width = Math.min(
                imageRect.width,
                imageRect.height * ratio
            );

            const height = Math.min(
                imageRect.height,
                imageRect.width / ratio
            );

            layer.style.width = width + "px";
            layer.style.height = height + "px";

            layer.style.left = (
                imageRect.left - canvasRect.left -
                canvas.clientLeft +
                (imageRect.width - width) / 2
            ) + "px";

            layer.style.top = (
                imageRect.top - canvasRect.top -
                canvas.clientTop +
                (imageRect.height - height) / 2
            ) + "px";

            // 已使用縮放後的實際尺寸，不重複縮放
            layer.style.transform = "none";
        }


        function render() {

            const floor = currentFloor();

            if (floor === activeFloor) {
                syncPosition();
                return;
            }

            activeFloor = floor;
            clearPanorama();
            displayedRoom = null;
            layout.classList.remove("room-info-open");
            layer.replaceChildren();
            sidebar.replaceChildren();
            mobile.hidden = true;

            const data = window.NCNUPosition.getRegions(floor);

            add(sidebar, "h2", "教室資訊");

            if (!data) {
                add(sidebar, "p", "此樓層尚未提供互動平面圖。");
                return;
            }

            add(sidebar, "p",
                "將滑鼠移至教室區域，即可預覽空間資訊。");

            layer.setAttribute("viewBox", data.viewBox);

            // POSITION-ASPECT-START
            layer.setAttribute(
                "preserveAspectRatio",
                "none"
            );
            // POSITION-ASPECT-END

            data.regions.forEach(region => {

                const path = document.createElementNS(NS, "path");

                path.setAttribute("d", region.d);
                path.setAttribute("data-hotspot", region.id);
                path.setAttribute("tabindex", "0");
                path.setAttribute("role", "button");

                const room = getRoom(region);

                path.setAttribute("aria-label",
                    room ? room.id + " " + room.name : region.id
                );

                path.classList.add("room-hotspot");

                const roomNumber =
                    (window.NCNU_ROOM_MAP || {})[region.id];

                if (roomNumber) {
                    path.dataset.room = roomNumber;
                }

                const tooltip =
                    document.createElementNS(NS, "title");

                tooltip.textContent = roomNumber
                    ? roomNumber + " 空間"
                    : region.id;

                path.appendChild(tooltip);

                path.addEventListener("pointerenter", event => {
                    if (event.pointerType === "mouse") {
                        preview(region);
                    }
                });

                path.addEventListener("focus", () => {
                    preview(region);
                });

                path.addEventListener("keydown", event => {
                    if (event.key === "Enter" || event.key === " ") {
                        event.preventDefault();
                        selectRegion(region, path);
                    }
                });

                layer.appendChild(path);
            });

            syncPosition();
        }

        // 區分點擊、拖曳及雙指縮放
        // 保留原本輪播程式的 pointer 事件

                // 區分點擊、拖曳及雙指縮放

        function hitRoom(event) {

            const target = document.elementFromPoint(
                event.clientX,
                event.clientY
            );

            const path = target &&
                target.closest(".room-hotspot");

            return path && layer.contains(path)
                ? path : null;
        }

        canvas.addEventListener("pointerdown", event => {
            if (event.pointerType === "mouse" && event.button !== 0) {
                gesture = null;
                return;
            }


            if (event.pointerType === "mouse" &&
                event.button !== 0) {
                gesture = null;
                return;
            }


            if (event.pointerType === "mouse" &&
                event.button !== 0) return;

            pointers.add(event.pointerId);

            if (pointers.size > 1) {
                gesture = null;
                return;
            }

            const path = hitRoom(event);

            gesture = path ? {
                path: path,
                x: event.clientX,
                y: event.clientY,
                id: event.pointerId
            } : null;

        }, true);

        canvas.addEventListener("pointermove", event => {

            if (!gesture) return;

            if (Math.hypot(
                event.clientX - gesture.x,
                event.clientY - gesture.y
            ) > 8) {
                gesture = null;
            }

        }, true);

        canvas.addEventListener("pointerup", event => {

            if (event.pointerType === "mouse" &&
                event.button !== 0) {
                pointers.delete(event.pointerId);
                gesture = null;
                return;
            }


            pointers.delete(event.pointerId);

            const saved = gesture;
            gesture = null;

            if (!saved ||
                saved.id !== event.pointerId ||
                pointers.size > 0) return;

            if (Math.hypot(
                event.clientX - saved.x,
                event.clientY - saved.y
            ) > 8) return;

            // 即使畫布捕捉了指標，仍辨識實際教室
            const path = hitRoom(event);

            if (!path || path !== saved.path) return;

            const data =
                window.NCNUPosition.getRegions(activeFloor);

            const region = data && data.regions.find(
                item => item.id === path.dataset.hotspot
            );

            if (region) {
                selectRegion(region, path);
            }

        }, true);

        function cancelGesture(event) {
            pointers.delete(event.pointerId);
            gesture = null;
        }

        canvas.addEventListener(
            "pointercancel", cancelGesture, true
        );

        canvas.addEventListener(
            "lostpointercapture", cancelGesture, true
        );


        /* POSITION-REFRESH-START */

        window.addEventListener(
            "ncnu:rooms-updated",
            () => {
                activeFloor = null;
                render();
            }
        );

        viewer.addEventListener(
            "viewer-floor-change",
            () => {
                activeFloor = null;
                render();
            }
        );

        /* POSITION-REFRESH-END */

        image.addEventListener("load", () => {
            render();
            syncPosition();
        });

        new MutationObserver(() => {
            render();
            syncPosition();
        }).observe(image, {
            attributes: true,
            attributeFilter: ["src", "style"]
        });

        new MutationObserver(() => {

            if (!viewer.hidden) {
                activeFloor = null;
                render();
                requestAnimationFrame(syncPosition);
            } else {
                gesture = null;
                pointers.clear();
                clearPanorama();
                displayedRoom = null;
                layout.classList.remove("room-info-open");
            }

        }).observe(viewer, {
            attributes: true,
            attributeFilter: ["hidden"]
        });

        if (window.ResizeObserver) {
            new ResizeObserver(syncPosition).observe(canvas);
        }

        window.addEventListener("resize", syncPosition);

        render();

        console.info("Figma 向量熱區定位已啟用");

        return true;
    }

    function start() {

        if (initialize()) return;

        const observer = new MutationObserver(() => {
            if (initialize()) observer.disconnect();
        });

        observer.observe(document.body, {
            childList: true,
            subtree: true
        });
    }

    if (document.readyState === "complete") {
        start();
    } else {
        window.addEventListener("load", start, { once: true });
    }

})();
