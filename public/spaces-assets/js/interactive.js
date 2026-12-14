document.addEventListener("DOMContentLoaded", function () {

    "use strict";

    // ==================================================
    // 共用工具
    // ==================================================

    const rooms = window.classroomData || [];

    function createElement(tag, className, text) {

        const element = document.createElement(tag);

        if (className) {
            element.className = className;
        }

        if (text !== undefined) {
            element.textContent = text;
        }

        return element;
    }

    function createButton(text, title, action) {

        const button = createElement(
            "button",
            "interactive-button",
            text
        );

        button.type = "button";
        button.title = title;
        button.setAttribute("aria-label", title);

        button.addEventListener("click", action);

        return button;
    }

    function clamp(value, min, max) {

        return Math.min(max, Math.max(min, value));

    }

    function currentFloor() {

        const button = document.querySelector(
            "#floor-buttons .active"
        );

        if (button) {
            return Number(button.dataset.floor);
        }

        const params =
            new URLSearchParams(window.location.search);

        const room =
            window.getClassroom?.(params.get("id"));

        return room ? room.floor : 1;

    }

    // ==================================================
    // 1. 建築外觀樓層互動
    // ==================================================

    const buildingVisual =
        document.querySelector(".building-visual");

    const buildingSection =
        document.getElementById("building-section");

    if (buildingVisual && buildingSection) {

        const overlay = createElement(
            "nav",
            "building-image-overlay"
        );

        overlay.setAttribute(
            "aria-label",
            "建築樓層快速導覽"
        );

        const summary = createElement(
            "div",
            "building-floor-summary",
            "選擇樓層以查看平面圖及教室資訊。"
        );

        summary.setAttribute("aria-live", "polite");

        buildingSection.appendChild(summary);

        function showFloorSummary(floor) {

            const count = rooms.filter(
                room => room.floor === floor
            ).length;

            const image =
                window.floorplanData?.[floor]?.image;

            summary.textContent =
                floor + " 樓｜" +
                count + " 筆教室資料｜" +
                (image ? "已設定平面圖" : "示意平面圖");

        }

        [4, 3, 2, 1].forEach(function (floor) {

            const link = createElement(
                "a",
                "building-overlay-floor",
                floor + "F"
            );

            link.href = "/?page=spaces-floorplan&floor=" + floor;

            link.addEventListener("mouseenter", function () {
                showFloorSummary(floor);
            });

            link.addEventListener("focus", function () {
                showFloorSummary(floor);
            });

            overlay.appendChild(link);

        });

        buildingVisual.appendChild(overlay);

        document.querySelectorAll(".building-floor-link")
            .forEach(function (link) {

                const url = new URL(
                    link.href,
                    window.location.href
                );

                const floor =
                    Number(url.searchParams.get("floor"));

                link.addEventListener("mouseenter", function () {
                    showFloorSummary(floor);
                });

                link.addEventListener("focus", function () {
                    showFloorSummary(floor);
                });

            });

    }

    // ==================================================
    // 2. 教室資訊預覽面板
    // ==================================================

    function createRoomPreview(anchor) {

        const panel = createElement(
            "section",
            "room-preview-panel"
        );

        panel.hidden = true;

        panel.setAttribute("aria-live", "polite");

        anchor.after(panel);

        function close() {

            panel.hidden = true;

            document.querySelectorAll(".map-marker.is-selected")
                .forEach(function (marker) {
                    marker.classList.remove("is-selected");
                });

        }

        function show(room) {

            panel.replaceChildren();

            const header = createElement(
                "div",
                "room-preview-header"
            );

            const heading = createElement("div");

            heading.append(
                createElement(
                    "p",
                    "room-preview-code",
                    room.id
                ),
                createElement("h3", "", room.name)
            );

            const closeButton = createButton(
                "關閉",
                "關閉教室資訊",
                close
            );

            header.append(heading, closeButton);

            const meta = createElement(
                "div",
                "room-preview-meta"
            );

            [
                ["所在樓層", room.floor + " 樓"],
                ["空間類型", room.type],
                ["容納人數", room.capacity + " 人"]
            ].forEach(function (item) {

                const block = createElement("div");

                block.append(
                    createElement("small", "", item[0]),
                    createElement("strong", "", item[1])
                );

                meta.appendChild(block);

            });

            const equipment = createElement(
                "div",
                "preview-equipment"
            );

            (room.equipment || []).forEach(function (item) {

                equipment.appendChild(
                    createElement("span", "", item)
                );

            });

            if (!equipment.children.length) {

                equipment.textContent = "尚未提供設備資訊";

            }

            const detailLink = createElement(
                "a",
                "space-button",
                "查看完整教室資訊"
            );

            detailLink.href =
                "/?page=spaces-classroom&id=" +
                encodeURIComponent(room.id);

            panel.append(
                header,
                meta,
                createElement("p", "", room.description || ""),
                createElement("h4", "", "教室設備"),
                equipment,
                detailLink
            );

            panel.hidden = false;

        }

        return { show, close };

    }

    // ==================================================
    // 3. 建立平面圖互動容器
    // ==================================================

    const map =
        document.getElementById("floorplan-map") ||
        document.getElementById("location-preview");

    if (!map) {
        return;
    }

    const isFloorplanPage =
        map.id === "floorplan-map";

    const viewer = createElement(
        "div",
        "interactive-viewer"
    );

    const toolbar = createElement(
        "div",
        "interactive-toolbar"
    );

    const viewport = createElement(
        "div",
        "interactive-viewport"
    );

    const stage = createElement(
        "div",
        "interactive-stage"
    );

    map.before(viewer);

    viewer.append(toolbar, viewport);

    viewport.appendChild(stage);

    stage.appendChild(map);

    // 縮放及拖曳狀態

    let scale = 1;
    let offsetX = 0;
    let offsetY = 0;

    const minScale = 1;
    const maxScale = 6;

    let calibrating = false;
    let calibrationPoint = null;
    let calibrationCode = "";

    let gestureMoved = false;
    let suppressClickUntil = 0;

    const pointers = new Map();

    const zoomValue = createElement(
        "span",
        "zoom-value",
        "100%"
    );

    zoomValue.setAttribute("aria-live", "polite");

    // 限制拖曳範圍，避免圖片移出畫面

    function applyTransform() {

        const width = stage.offsetWidth;
        const height = stage.offsetHeight;

        offsetX = clamp(
            offsetX,
            Math.min(0, viewport.clientWidth - width * scale),
            0
        );

        offsetY = clamp(
            offsetY,
            Math.min(0, viewport.clientHeight - height * scale),
            0
        );

        stage.style.transform =
            "translate(" +
            offsetX + "px," +
            offsetY + "px) scale(" +
            scale + ")";

        zoomValue.textContent =
            Math.round(scale * 100) + "%";

    }

    // 以指定位置為中心縮放

    function zoomAt(nextScale, clientX, clientY) {

        const rect = viewport.getBoundingClientRect();

        const x = clientX - rect.left - viewport.clientLeft;
        const y = clientY - rect.top - viewport.clientTop;

        nextScale = clamp(
            nextScale,
            minScale,
            maxScale
        );

        const ratio = nextScale / scale;

        offsetX = x - (x - offsetX) * ratio;
        offsetY = y - (y - offsetY) * ratio;

        scale = nextScale;

        applyTransform();

    }

    function zoomCenter(factor) {

        const rect = viewport.getBoundingClientRect();

        zoomAt(
            scale * factor,
            rect.left + rect.width / 2,
            rect.top + rect.height / 2
        );

    }

    function resetView() {

        scale = 1;
        offsetX = 0;
        offsetY = 0;

        applyTransform();

    }

    // ==================================================
    // 4. 建立操作工具列
    // ==================================================

    toolbar.append(
        createButton("＋", "放大平面圖", function () {
            zoomCenter(1.25);
        }),

        createButton("－", "縮小平面圖", function () {
            zoomCenter(0.8);
        }),

        zoomValue,

        createButton("重設", "重設平面圖視角", resetView)
    );

    const fullscreenButton = createButton(
        "全螢幕",
        "切換全螢幕",
        async function () {

            try {

                if (document.fullscreenElement === viewer) {

                    await document.exitFullscreen();

                } else if (viewer.requestFullscreen) {

                    await viewer.requestFullscreen();

                }

            } catch (error) {

                window.alert("目前瀏覽器無法啟用全螢幕。");

            }

        }
    );

    if (!document.fullscreenEnabled) {

        fullscreenButton.disabled = true;

        fullscreenButton.title =
            "目前瀏覽器不支援此全螢幕功能";

    }

    toolbar.appendChild(fullscreenButton);

    document.addEventListener(
        "fullscreenchange",
        function () {

            fullscreenButton.textContent =
                document.fullscreenElement === viewer
                    ? "離開全螢幕"
                    : "全螢幕";

            requestAnimationFrame(resetView);

        }
    );

    const help = createElement(
        "p",
        "interactive-help",
        "使用滑鼠滾輪縮放、按住拖曳，手機可使用雙指縮放。"
    );

    viewer.appendChild(help);

    // ==================================================
    // 5. 滑鼠滾輪縮放
    // ==================================================

    viewport.addEventListener(
        "wheel",
        function (event) {

            event.preventDefault();

            const factor =
                event.deltaY < 0 ? 1.12 : 0.89;

            zoomAt(
                scale * factor,
                event.clientX,
                event.clientY
            );

        },
        { passive: false }
    );

    // ==================================================
    // 6. 滑鼠拖曳及手機雙指縮放
    // ==================================================

    viewport.addEventListener(
        "pointerdown",
        function (event) {

            if (
                event.pointerType === "mouse" &&
                event.button !== 0
            ) {
                return;
            }

            if (
                !calibrating &&
                event.target.closest(".map-marker")
            ) {
                return;
            }

            if (pointers.size === 0) {

                gestureMoved = false;

            }

            pointers.set(event.pointerId, {
                x: event.clientX,
                y: event.clientY,
                startX: event.clientX,
                startY: event.clientY
            });

            if (!calibrating) {

                viewport.setPointerCapture(event.pointerId);

                viewport.classList.add("is-dragging");

            }

        }
    );

    viewport.addEventListener(
        "pointermove",
        function (event) {

            const previous = pointers.get(event.pointerId);

            if (!previous) {
                return;
            }

            const oldPoints = Array.from(pointers.values());

            const dx = event.clientX - previous.x;
            const dy = event.clientY - previous.y;

            pointers.set(event.pointerId, {
                ...previous,
                x: event.clientX,
                y: event.clientY
            });

            if (
                Math.hypot(
                    event.clientX - previous.startX,
                    event.clientY - previous.startY
                ) > 5
            ) {

                gestureMoved = true;

            }

            // 校正模式下不移動圖片
            if (calibrating) {
                return;
            }

            if (pointers.size === 1) {

                if (gestureMoved) {

                    offsetX += dx;
                    offsetY += dy;

                    applyTransform();

                }

            } else if (pointers.size === 2) {

                gestureMoved = true;

                const newPoints =
                    Array.from(pointers.values());

                const oldDistance = Math.hypot(
                    oldPoints[0].x - oldPoints[1].x,
                    oldPoints[0].y - oldPoints[1].y
                );

                const newDistance = Math.hypot(
                    newPoints[0].x - newPoints[1].x,
                    newPoints[0].y - newPoints[1].y
                );

                const oldCenterX =
                    (oldPoints[0].x + oldPoints[1].x) / 2;

                const oldCenterY =
                    (oldPoints[0].y + oldPoints[1].y) / 2;

                const centerX =
                    (newPoints[0].x + newPoints[1].x) / 2;

                const centerY =
                    (newPoints[0].y + newPoints[1].y) / 2;

                offsetX += centerX - oldCenterX;
                offsetY += centerY - oldCenterY;

                if (oldDistance > 0) {

                    zoomAt(
                        scale * newDistance / oldDistance,
                        centerX,
                        centerY
                    );

                }

            }

        }
    );

    function finishPointer(event) {

        pointers.delete(event.pointerId);

        if (gestureMoved) {

            suppressClickUntil = Date.now() + 350;

        }

        if (pointers.size === 0) {

            viewport.classList.remove("is-dragging");

        }

        if (viewport.hasPointerCapture(event.pointerId)) {

            viewport.releasePointerCapture(event.pointerId);

        }

    }

    viewport.addEventListener("pointerup", finishPointer);
    viewport.addEventListener("pointercancel", finishPointer);
    viewport.addEventListener("pointerleave", function (event) {

        if (!viewport.hasPointerCapture(event.pointerId)) {

            finishPointer(event);

        }

    });

    // ==================================================
    // 7. 教室位置標記及資訊預覽
    // ==================================================

    const preview = isFloorplanPage
        ? createRoomPreview(viewer)
        : null;

    const markerLayer =
        document.getElementById("map-markers");

    const floorImage =
        document.getElementById("floorplan-image");

    function imageIsReady() {

        return Boolean(
            floorImage &&
            !floorImage.hidden &&
            floorImage.complete &&
            floorImage.naturalWidth > 0
        );

    }

    function refreshMarkers() {

        if (!markerLayer) {
            return;
        }

        const floor = currentFloor();

        const status =
            window.svgFloorplanStatus?.[floor];

        const requiresVerification =
            Boolean(status && !status.verified);

        const hasImage = imageIsReady();

        markerLayer.hidden = false;

        let visibleCount = 0;

        markerLayer.querySelectorAll(".map-marker")
            .forEach(function (marker) {

                const url = new URL(
                    marker.href,
                    window.location.href
                );

                const room = window.getClassroom?.(
                    url.searchParams.get("id")
                );

                if (!room) {

                    marker.hidden = true;

                    return;

                }

                // 正式 SVG 僅顯示已校正的教室
                const allowed =
                    !requiresVerification ||
                    (room.positionVerified && hasImage);

                marker.hidden = !allowed;

                if (allowed) {

                    visibleCount++;

                    marker.style.left =
                        room.position.x + "%";

                    marker.style.top =
                        room.position.y + "%";

                    marker.classList.toggle(
                        "is-verified",
                        Boolean(room.positionVerified)
                    );

                }

            });

        const note =
            document.getElementById("floorplan-note");

        if (note && requiresVerification) {

            note.textContent = hasImage
                ? "目前顯示 " + visibleCount +
                  " 個已校正位置；其餘教室座標尚待確認。"
                : "SVG 平面圖尚未成功載入，暫不顯示正式位置標記。";

        }

    }

    // 點選教室標記時先顯示資訊預覽

    if (markerLayer && preview) {

        markerLayer.addEventListener(
            "click",
            function (event) {

                const marker =
                    event.target.closest(".map-marker");

                if (!marker) {
                    return;
                }

                event.preventDefault();

                if (
                    calibrating ||
                    Date.now() < suppressClickUntil
                ) {
                    return;
                }

                const url = new URL(
                    marker.href,
                    window.location.href
                );

                const room = window.getClassroom?.(
                    url.searchParams.get("id")
                );

                if (!room) {
                    return;
                }

                markerLayer.querySelectorAll(".map-marker")
                    .forEach(function (item) {

                        item.classList.toggle(
                            "is-selected",
                            item === marker
                        );

                    });

                preview.show(room);

            }
        );

    }

    // 樓層教室列表也提供資訊預覽

    const floorClassrooms =
        document.getElementById("floor-classrooms");

    if (floorClassrooms && preview) {

        floorClassrooms.addEventListener(
            "click",
            function (event) {

                const link =
                    event.target.closest(".floor-room-link");

                if (!link) {
                    return;
                }

                const url = new URL(
                    link.href,
                    window.location.href
                );

                const room = window.getClassroom?.(
                    url.searchParams.get("id")
                );

                if (room) {

                    event.preventDefault();

                    preview.show(room);

                    viewer.scrollIntoView({
                        block: "start",
                        behavior: "auto"
                    });

                }

            }
        );

    }

    // ==================================================
    // 8. 座標校正模式
    // 僅產生座標設定，不直接修改正式資料
    // ==================================================

    let coordinatePanel = null;
    let roomSelect = null;
    let coordinateOutput = null;
    let calibrationButton = null;

    if (isFloorplanPage) {

        coordinatePanel = createElement(
            "section",
            "coordinate-panel"
        );

        coordinatePanel.hidden = true;

        const heading = createElement(
            "h3",
            "",
            "教室位置座標校正"
        );

        const description = createElement(
            "p",
            "",
            "選擇教室後點選 SVG 圖面位置，系統將產生百分比座標。此功能不會直接修改教室資料。"
        );

        roomSelect = createElement("select");

        roomSelect.setAttribute(
            "aria-label",
            "選擇欲校正的教室"
        );

        coordinateOutput = createElement(
            "pre",
            "",
            "請先選擇教室，再點選平面圖。"
        );

        coordinateOutput.setAttribute(
            "aria-live",
            "polite"
        );

        const copyButton = createButton(
            "複製座標",
            "複製教室座標設定",
            async function () {

                if (!calibrationCode) {

                    window.alert("請先點選教室位置。");

                    return;

                }

                try {

                    await navigator.clipboard.writeText(
                        calibrationCode
                    );

                    window.alert("座標已複製。");

                } catch (error) {

                    window.prompt(
                        "請手動複製以下座標：",
                        calibrationCode
                    );

                }

            }
        );

        coordinatePanel.append(
            heading,
            description,
            roomSelect,
            coordinateOutput,
            copyButton
        );

        viewer.after(coordinatePanel);

        function updateRoomOptions() {

            roomSelect.replaceChildren();

            const placeholder = createElement(
                "option",
                "",
                "請選擇教室"
            );

            placeholder.value = "";

            roomSelect.appendChild(placeholder);

            rooms.filter(
                room => room.floor === currentFloor()
            ).forEach(function (room) {

                const option = createElement(
                    "option",
                    "",
                    room.id + "｜" + room.name
                );

                option.value = room.id;

                roomSelect.appendChild(option);

            });

        }

        function clearCalibration() {

            calibrationCode = "";

            coordinateOutput.textContent =
                "請先選擇教室，再點選平面圖。";

            if (calibrationPoint) {

                calibrationPoint.remove();

                calibrationPoint = null;

            }

        }

        function stopCalibration() {

            calibrating = false;

            coordinatePanel.hidden = true;

            viewport.classList.remove("is-calibrating");

            calibrationButton.classList.remove("is-active");

            calibrationButton.setAttribute(
                "aria-pressed",
                "false"
            );

            clearCalibration();

        }

        calibrationButton = createButton(
            "座標校正",
            "切換教室座標校正模式",
            function () {

                if (calibrating) {

                    stopCalibration();

                    return;

                }

                if (!imageIsReady()) {

                    window.alert(
                        "請先選擇具有有效 SVG 平面圖的樓層。"
                    );

                    return;

                }

                calibrating = true;

                resetView();

                coordinatePanel.hidden = false;

                viewport.classList.add("is-calibrating");

                calibrationButton.classList.add("is-active");

                calibrationButton.setAttribute(
                    "aria-pressed",
                    "true"
                );

                updateRoomOptions();

            }
        );

        calibrationButton.setAttribute(
            "aria-pressed",
            "false"
        );

        toolbar.appendChild(calibrationButton);

        roomSelect.addEventListener(
            "change",
            clearCalibration
        );

        // 取得 SVG 圖片實際百分比座標

        viewport.addEventListener(
            "click",
            function (event) {

                if (!calibrating) {
                    return;
                }

                event.preventDefault();
                event.stopPropagation();

                if (
                    Date.now() < suppressClickUntil ||
                    !imageIsReady()
                ) {
                    return;
                }

                if (!roomSelect.value) {

                    coordinateOutput.textContent =
                        "請先在下方選擇欲校正的教室。";

                    return;

                }

                const rect =
                    floorImage.getBoundingClientRect();

                const naturalRatio =
                    floorImage.naturalWidth /
                    floorImage.naturalHeight;

                // 計算 object-fit: contain 的實際圖像範圍

                let imageWidth = rect.width;
                let imageHeight = rect.height;

                if (rect.width / rect.height > naturalRatio) {

                    imageWidth = rect.height * naturalRatio;

                } else {

                    imageHeight = rect.width / naturalRatio;

                }

                const imageLeft =
                    rect.left + (rect.width - imageWidth) / 2;

                const imageTop =
                    rect.top + (rect.height - imageHeight) / 2;

                const x =
                    (event.clientX - imageLeft) /
                    imageWidth * 100;

                const y =
                    (event.clientY - imageTop) /
                    imageHeight * 100;

                if (x < 0 || x > 100 || y < 0 || y > 100) {

                    coordinateOutput.textContent =
                        "請點選實際 SVG 圖面範圍。";

                    return;

                }

                if (calibrationPoint) {

                    calibrationPoint.remove();

                }

                calibrationPoint = createElement(
                    "span",
                    "calibration-point"
                );

                const mapRect =
                    map.getBoundingClientRect();

                calibrationPoint.style.left =
                    (event.clientX - mapRect.left) /
                    mapRect.width * 100 + "%";

                calibrationPoint.style.top =
                    (event.clientY - mapRect.top) /
                    mapRect.height * 100 + "%";

                map.appendChild(calibrationPoint);

                calibrationCode =
                    JSON.stringify(roomSelect.value) +
                    ": { floor: " +
                    currentFloor() +
                    ", x: " +
                    x.toFixed(2) +
                    ", y: " +
                    y.toFixed(2) +
                    " },";

                coordinateOutput.textContent =
                    calibrationCode;

            },
            true
        );

        // 切換樓層後清除校正狀態

        document.getElementById("floor-buttons")
            ?.addEventListener("click", function () {

                stopCalibration();

                preview?.close();

                resetView();

                refreshMarkers();

            });

    }

    // ==================================================
    // 9. 教室詳細資訊頁面位置標記
    // ==================================================

    function refreshDetailMarker() {

        const marker =
            document.getElementById("location-marker");

        const image =
            document.getElementById("location-image");

        if (!marker) {
            return;
        }

        const params =
            new URLSearchParams(window.location.search);

        const room =
            window.getClassroom?.(params.get("id"));

        if (!room) {
            return;
        }

        const status =
            window.svgFloorplanStatus?.[room.floor];

        if (status && !status.verified) {

            const validImage =
                image &&
                !image.hidden &&
                image.complete &&
                image.naturalWidth > 0;

            marker.hidden = !(
                room.positionVerified && validImage
            );

            if (!marker.hidden) {

                marker.style.left =
                    room.position.x + "%";

                marker.style.top =
                    room.position.y + "%";

                document.getElementById("location-note")
                    .textContent =
                        "目前顯示已校正的教室位置。";

            }

        }

    }

    // ==================================================
    // 10. 圖片載入及視窗尺寸變更
    // ==================================================

    map.querySelectorAll("img")
        .forEach(function (image) {

            image.addEventListener("load", function () {

                resetView();

                refreshMarkers();

                refreshDetailMarker();

            });

            image.addEventListener("error", function () {

                refreshMarkers();

                refreshDetailMarker();

            });

        });

    window.addEventListener("resize", function () {

        applyTransform();

    });

    refreshMarkers();

    refreshDetailMarker();

    resetView();

});
