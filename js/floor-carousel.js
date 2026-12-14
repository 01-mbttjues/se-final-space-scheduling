(async function () {

    "use strict";

    // 五層樓資料：一樓及五樓暫無平面圖

    const floors = [
        { number: 1, name: "一樓", image: "" },
        {
            number: 2,
            name: "二樓",
            image: "images/floorplans/floor2.svg"
        },
        {
            number: 3,
            name: "三樓",
            image: "images/floorplans/floor3.svg"
        },
        {
            number: 4,
            name: "四樓",
            image: "images/floorplans/floor4.svg"
        },
        { number: 5, name: "五樓", image: "" }
    ];

    // FLOORPLAN-STORE-INTEGRATION
    if (window.NCNUFloorplans) {
        try {
            await window.NCNUFloorplans.ready;

            floors.forEach(floor => {
                floor.image = window.NCNUFloorplans
                    .get(floor.number).image;
            });

        } catch (error) {
            console.error("平面圖資料庫載入失敗", error);
        }
    }

    // 自動輪播僅播放已有平面圖的樓層

    const availableFloors = floors.filter(f => f.image).map(f => f.number);

    const AUTO_INTERVAL = 5000;

    function initialize() {

        const layout = document.querySelector(
            ".floor-sync-layout"
        );

        if (!layout) {
            return false;
        }

        if (document.getElementById("floor-carousel")) {
            return true;
        }

        // ======================================
        // 建立平面圖輪播 HTML
        // ======================================

        const carousel = document.createElement("section");

        carousel.id = "floor-carousel";
        carousel.className = "floor-carousel";

        carousel.setAttribute(
            "aria-label",
            "樓層平面圖輪播"
        );

        carousel.innerHTML = `
            <div class="floor-carousel-header">

                <span class="floor-carousel-badge">
                    2F
                </span>

                <div class="floor-carousel-heading">
                    <h3>二樓平面圖</h3>
                    <p>點擊或左右滑動查看</p>
                </div>

                <span class="floor-carousel-count">
                    2 / 5
                </span>

            </div>

            <div class="floor-carousel-stage">

                <img
                    class="floor-carousel-image"
                    alt="樓層平面圖"
                    role="button"
                    tabindex="0"
                    draggable="false"
                    hidden>

                <span class="floor-carousel-empty"
                      aria-live="polite"
                      hidden>
                </span>

                <button
                    type="button"
                    class="floor-carousel-arrow
                           floor-carousel-prev"
                    aria-label="上一樓">
                    &#8249;
                </button>

                <button
                    type="button"
                    class="floor-carousel-arrow
                           floor-carousel-next"
                    aria-label="下一樓">
                    &#8250;
                </button>

            </div>

            <div class="floor-carousel-dots"></div>

            <div class="floor-carousel-actions">

                <button
                    type="button"
                    class="floor-carousel-play">
                    開始自動輪播
                </button>

                <button
                    type="button"
                    class="floor-carousel-expand">
                    放大查看
                </button>

                <a class="floor-carousel-open"
                   href="floorplan.html?floor=2">
                    查看完整平面圖
                </a>

            </div>

            <p class="floor-carousel-hint">
                左右滑動切換樓層，點擊圖片放大查看
            </p>
        `;

        layout.after(carousel);

        // ======================================
        // 建立全螢幕平面圖查看 HTML
        // ======================================

        const viewer = document.createElement("section");

        viewer.className = "floor-viewer";
        viewer.hidden = true;
            viewer.querySelector(".floor-viewer-canvas")?.classList.remove("is-panning");

        viewer.setAttribute("role", "dialog");
        viewer.setAttribute("aria-modal", "true");
        viewer.setAttribute("aria-label", "平面圖放大查看");

        viewer.innerHTML = `
            <div class="floor-viewer-header">

                <h3>樓層平面圖</h3>

                <button
                    type="button"
                    class="floor-viewer-close"
                    aria-label="關閉平面圖">
                    ×
                </button>

            </div>

            <div class="floor-viewer-canvas">

                <img
                    class="floor-viewer-image"
                    alt="放大平面圖"
                    draggable="false">

            </div>

            <div class="floor-viewer-toolbar">

                <button type="button" data-action="out"
                        aria-label="縮小">
                    −
                </button>

                <span class="floor-viewer-percent">
                    100%
                </span>

                <button type="button" data-action="in"
                        aria-label="放大">
                    +
                </button>

                <button type="button" data-action="reset">
                    重設
                </button>

                <a class="floor-viewer-open"
                   href="floorplan.html?floor=2">
                    完整頁面
                </a>

            </div>
        `;

        document.body.appendChild(viewer);

        // ======================================
        // 取得介面元素
        // ======================================

        const badge = carousel.querySelector(
            ".floor-carousel-badge"
        );

        const title = carousel.querySelector("h3");

        const count = carousel.querySelector(
            ".floor-carousel-count"
        );

        const image = carousel.querySelector(
            ".floor-carousel-image"
        );

        const stage = carousel.querySelector(
            ".floor-carousel-stage"
        );

        const empty = carousel.querySelector(
            ".floor-carousel-empty"
        );

        const dots = carousel.querySelector(
            ".floor-carousel-dots"
        );

        const playButton = carousel.querySelector(
            ".floor-carousel-play"
        );

        const expandButton = carousel.querySelector(
            ".floor-carousel-expand"
        );

        const openLink = carousel.querySelector(
            ".floor-carousel-open"
        );

        const viewerImage = viewer.querySelector("img");

        const viewerCanvas = viewer.querySelector(
            ".floor-viewer-canvas"
        );

        const viewerPercent = viewer.querySelector(
            ".floor-viewer-percent"
        );

        const viewerClose = viewer.querySelector(
            ".floor-viewer-close"
        );

        // ======================================
        // 統一輪播狀態
        // ======================================

        let currentFloor = 2;

        let autoTimer = null;

        let imageVersion = 0;

        let syncing = false;

        let imageReady = false;

        let previousFocus = null;

        let previousOverflow = "";

        let backgroundStates = [];

        // ======================================
        // 自動輪播控制
        // ======================================

        function stopAuto() {

            clearInterval(autoTimer);

            autoTimer = null;

            playButton.textContent = "開始自動輪播";

            playButton.setAttribute(
                "aria-pressed", "false"
            );
        }

        function startAuto() {

            stopAuto();

            playButton.textContent = "暫停輪播";

            playButton.setAttribute(
                "aria-pressed", "true"
            );

            autoTimer = setInterval(function () {

                if (document.hidden || !viewer.hidden) {
                    return;
                }

                const index =
                    availableFloors.indexOf(currentFloor);

                const next =
                    availableFloors[
                        (index + 1) % availableFloors.length
                    ];

                showFloor(next, true);

            }, AUTO_INTERVAL);
        }

        playButton.addEventListener("click", function () {

            if (autoTimer !== null) {
                stopAuto();
            } else {
                startAuto();
            }
        });

        // ======================================
        // 與既有建築樓層發光同步
        // ======================================

        function syncBuilding(number) {

            const button = layout.querySelector(
                '.floor-v5-quick [data-floor="' +
                number + '"]'
            );

            if (!button) {
                return;
            }

            syncing = true;

            try {

                // 呼叫既有快捷按鈕事件
                // 不另外建立樓層著色邏輯

                button.click();

            } finally {

                syncing = false;
            }
        }

        // ======================================
        // 顯示指定樓層
        // ======================================

        function showFloor(number, sync = true) {

            number = Number(number);

            const floor = floors.find(
                item => item.number === number
            );

            if (!floor) {
                return;
            }

            currentFloor = number;

            badge.textContent = number + "F";

            title.textContent = floor.name + "平面圖";

            count.textContent = number + " / 5";

            openLink.href =
                "floorplan.html?floor=" + number;

            openLink.hidden = !floor.image;

            imageReady = false;

            image.hidden = true;

            image.removeAttribute("src");

            empty.hidden = true;

            expandButton.disabled = true;

            const version = ++imageVersion;

            dots.querySelectorAll("[data-floor]")
                .forEach(function (button) {

                    const active =
                        Number(button.dataset.floor) === number;

                    button.classList.toggle(
                        "is-active", active
                    );

                    button.setAttribute(
                        "aria-pressed", String(active)
                    );
                });

            if (floor.image) {

                const preload = new Image();

                preload.onload = function () {

                    if (version !== imageVersion) {
                        return;
                    }

                    image.src = floor.image;

                    image.alt =
                        floor.name + "原始平面圖，點擊放大";

                    image.hidden = false;

                    imageReady = true;

                    expandButton.disabled = false;
                };

                preload.onerror = function () {

                    if (version !== imageVersion) {
                        return;
                    }

                    empty.hidden = false;

                    empty.textContent = "平面圖載入失敗";
                };

                preload.src = floor.image;

            } else {

                // 一樓及五樓保持空白

                empty.hidden = false;

                empty.textContent = "尚未提供平面圖";
            }

            if (sync) {
                syncBuilding(number);
            }
        }

        // ======================================
        // 建立五層樓切換按鈕
        // ======================================

        floors.forEach(function (floor) {

            const button = document.createElement("button");

            button.type = "button";

            button.className = "floor-carousel-dot";

            button.dataset.floor = floor.number;

            button.textContent = floor.number + "F";

            button.addEventListener("click", function () {

                stopAuto();

                showFloor(floor.number);
            });

            dots.appendChild(button);
        });

        function changeFloor(direction) {

            stopAuto();

            const next =
                ((currentFloor - 1 + direction + 5) % 5) + 1;

            showFloor(next);
        }

        carousel.querySelector(".floor-carousel-prev")
            .addEventListener("click", function () {
                changeFloor(-1);
            });

        carousel.querySelector(".floor-carousel-next")
            .addEventListener("click", function () {
                changeFloor(1);
            });

        // ======================================
        // 手機左右滑動輪播
        // ======================================

        let swipeStart = null;

        let lastSwipe = 0;

        stage.addEventListener("pointerdown", function (event) {

            if (event.target.closest("button")) {
                return;
            }

            swipeStart = {
                id: event.pointerId,
                x: event.clientX,
                y: event.clientY
            };

        });

        stage.addEventListener("pointerup", function (event) {

            if (!swipeStart ||
                swipeStart.id !== event.pointerId) {
                return;
            }

            const dx = event.clientX - swipeStart.x;

            const dy = event.clientY - swipeStart.y;

            swipeStart = null;

            // 水平滑動才切換，保留手機垂直捲動

            if (Math.abs(dx) > 45 &&
                Math.abs(dx) > Math.abs(dy) * 1.3) {

                lastSwipe = Date.now();

                changeFloor(dx < 0 ? 1 : -1);
            }
        });

        stage.addEventListener("pointercancel", function () {
            swipeStart = null;
        });

        // ======================================
        // 建築及快捷按鈕觸控連動
        // ======================================

        function getFloor(target) {

            if (!(target instanceof Element)) {
                return null;
            }

            const element = target.closest(
                "[data-native-floor-shape], " +
                "[data-native-floor], " +
                ".floor-v5-quick [data-floor]"
            );

            if (!element || !layout.contains(element)) {
                return null;
            }

            const number = Number(
                element.getAttribute("data-native-floor-shape") ||
                element.getAttribute("data-native-floor") ||
                element.getAttribute("data-floor")
            );

            return number >= 1 && number <= 5
                ? number : null;
        }

        layout.addEventListener("click", function (event) {

            if (syncing) {
                return;
            }

            const number = getFloor(event.target);

            if (number === null) {
                return;
            }

            stopAuto();

            showFloor(number, false);
        });

        // 監聽原有建築發光狀態
        // 電腦滑鼠移入時也同步輪播

        const observer = new MutationObserver(function () {

            const selected = layout.querySelector(
                ".floor-v5-quick button.is-active"
            );

            if (!selected) {
                return;
            }

            const number = Number(selected.dataset.floor);

            if (number !== currentFloor &&
                number >= 1 && number <= 5) {

                stopAuto();

                showFloor(number, false);
            }
        });

        const quick = layout.querySelector(".floor-v5-quick");

        if (quick) {

            observer.observe(quick, {
                subtree: true,
                attributes: true,
                attributeFilter: ["class"]
            });
        }

        // ======================================
        // 全螢幕縮放控制
        // ======================================

        let scale = 1;

        let offsetX = 0;

        let offsetY = 0;

        const pointers = new Map();

        let previousDistance = 0;

        let previousPoint = null;

        function applyTransform() {

            const width = viewerCanvas.clientWidth;

            const height = viewerCanvas.clientHeight;

            const ratio =
                viewerImage.naturalWidth /
                (viewerImage.naturalHeight || 1);

            const fitWidth = ratio
                ? Math.min(width, height * ratio)
                : width;

            const fitHeight = ratio
                ? Math.min(height, width / ratio)
                : height;

            const maxX = Math.max(
                0, (fitWidth * scale - width) / 2
            );

            const maxY = Math.max(
                0, (fitHeight * scale - height) / 2
            );

            offsetX = Math.max(
                -maxX, Math.min(maxX, offsetX)
            );

            offsetY = Math.max(
                -maxY, Math.min(maxY, offsetY)
            );

            viewerImage.style.transform =
                `translate(${offsetX}px, ${offsetY}px)
                 scale(${scale})`;

            viewerPercent.textContent =
                Math.round(scale * 100) + "%";
        }

        function setZoom(value) {

            scale = Math.max(1, Math.min(5, value));

            if (scale === 1) {

                offsetX = 0;
                offsetY = 0;
            }

            applyTransform();
        }

        function resetZoom() {

            scale = 1;

            offsetX = 0;

            offsetY = 0;

            applyTransform();
        }

        // ======================================
        // 點擊圖片開啟全螢幕
        // ======================================

        
        /* VIEWER-FLOORS-START */

        let viewerFloor = 2;

        const floorNav = document.createElement("nav");

        floorNav.className = "viewer-floor-nav";
        floorNav.setAttribute("aria-label", "樓層切換");

        floorNav.innerHTML = `
            <button type="button" data-step="-1"
                aria-label="上一樓層">‹</button>

            <button type="button" data-view-floor="1">1F</button>
            <button type="button" data-view-floor="2">2F</button>
            <button type="button" data-view-floor="3">3F</button>
            <button type="button" data-view-floor="4">4F</button>
            <button type="button" data-view-floor="5">5F</button>

            <button type="button" data-step="1"
                aria-label="下一樓層">›</button>
        `;

        viewer.querySelector("h3").parentElement
            .insertAdjacentElement("afterend", floorNav);

        // 無平面圖時顯示提示
        const viewerEmpty = document.createElement("div");

        viewerEmpty.className = "viewer-floor-empty";
        viewerEmpty.hidden = true;

        viewerCanvas.appendChild(viewerEmpty);

        function updateFloorButtons() {

            floorNav.querySelectorAll("[data-view-floor]")
                .forEach(button => {

                    const active =
                        Number(button.dataset.viewFloor)
                        === viewerFloor;

                    button.classList.toggle("is-active", active);

                    button.setAttribute(
                        "aria-pressed", String(active)
                    );
                });
        }

        function switchViewerFloor(number) {

            number = ((Number(number) - 1 + 5) % 5) + 1;

            const floor = floors.find(
                item => item.number === number
            );

            if (!floor) return;

            viewerFloor = number;

            // 清除舊樓層的操作狀態
            pointers.clear();

            previousDistance = 0;
            previousPoint = null;

            viewerCanvas.classList.remove("is-panning");

            viewer.querySelector("h3").textContent =
                number + "F " + floor.name + "平面圖";

            viewer.querySelector(".room-viewer-layout")
                ?.classList.remove("room-info-open");

            // 清除上一樓層的教室熱區
            

            const sidebar = viewer.querySelector(
                ".room-viewer-sidebar"
            );

            if (sidebar) {

                sidebar.replaceChildren();

                const heading = document.createElement("h2");
                heading.textContent = "教室完整資訊";

                const message = document.createElement("p");

                message.textContent = floor.image
                    ? "請點擊平面圖中的教室"
                    : "此樓層尚未提供平面圖";

                sidebar.append(heading, message);
                sidebar.scrollTop = 0;
            }

            // 切換圖片
            viewerImage.dataset.floor = String(number);
            viewerImage.hidden = !floor.image;
            viewerEmpty.hidden = Boolean(floor.image);

            if (floor.image) {

                viewerImage.src = floor.image;

                viewerImage.alt =
                    floor.name + "樓層平面圖";

            } else {

                viewerImage.removeAttribute("src");

                viewerEmpty.textContent =
                    number + "F 尚未提供平面圖";
            }

            viewer.querySelectorAll(
                ".floor-viewer-toolbar [data-action]"
            ).forEach(button => {

                button.disabled = !floor.image;
            });

            resetZoom();
            updateFloorButtons();

            // 通知教室資訊模組更新
            viewer.dispatchEvent(
                new CustomEvent("viewer-floor-change", {
                    detail: { floor: number }
                })
            );
        }

        floorNav.addEventListener("click", function (event) {

            const button = event.target.closest("button");

            if (!button) return;

            if (button.dataset.viewFloor) {

                switchViewerFloor(
                    Number(button.dataset.viewFloor)
                );

            } else if (button.dataset.step) {

                switchViewerFloor(
                    viewerFloor + Number(button.dataset.step)
                );
            }
        });

        // 開啟視窗時同步目前樓層
        new MutationObserver(function () {

            if (!viewer.hidden) {

                viewerFloor = currentFloor;

                updateFloorButtons();

                viewerEmpty.hidden = true;
                viewerImage.hidden = false;

                viewer.querySelectorAll(
                    ".floor-viewer-toolbar [data-action]"
                ).forEach(button => {
                    button.disabled = false;
                });
            }

        }).observe(viewer, {
            attributes: true,
            attributeFilter: ["hidden"]
        });

        /* VIEWER-FLOORS-END */

        

        


        


        


        /* VIEWER-SEARCH-START */

        const searchTab = document.createElement("button");

        searchTab.type = "button";
        searchTab.className = "viewer-search-tab";
        searchTab.textContent = "搜尋";

        floorNav.querySelector('[data-view-floor="5"]').after(searchTab);

        const searchPanel = document.createElement("section");

        searchPanel.className = "viewer-search-panel";
        searchPanel.hidden = true;

        searchPanel.innerHTML = `
            <div class="viewer-search-content">
                <h2>管理學院空間搜尋</h2>
                <p>搜尋教室編號、空間名稱或設備</p>

                <div class="viewer-search-controls">
                    <input type="search"
                        placeholder="輸入教室編號或關鍵字"
                        aria-label="搜尋空間">

                    <select aria-label="篩選樓層">
                        <option value="">全部樓層</option>
                        <option value="1">1F</option>
                        <option value="2">2F</option>
                        <option value="3">3F</option>
                        <option value="4">4F</option>
                        <option value="5">5F</option>
                    </select>
                </div>

                <p class="viewer-search-count"
                    aria-live="polite"></p>

                <div class="viewer-search-results"></div>
            </div>
        `;

        floorNav.after(searchPanel);

        const searchInput =
            searchPanel.querySelector("input");

        const searchFloor =
            searchPanel.querySelector("select");

        const searchResults =
            searchPanel.querySelector(".viewer-search-results");

        const searchCount =
            searchPanel.querySelector(".viewer-search-count");

        let searchMode = false;
        let searchVersion = 0;

        function createSearchText(tag, value, className) {

            const node = document.createElement(tag);

            node.textContent = String(value ?? "");

            if (className) node.className = className;

            return node;
        }

        function closeSearch() {

            searchMode = false;
            searchPanel.hidden = true;

            viewer.classList.remove("is-searching");

            searchTab.classList.remove("is-active");
            searchTab.setAttribute("aria-pressed", "false");
        }

        function locateSearchRoom(room) {

            const version = ++searchVersion;

            closeSearch();

            switchViewerFloor(Number(room.floor));

            const started = Date.now();

            function locate() {

                if (version !== searchVersion ||
                    viewer.hidden || searchMode) return;

                const mapping = window.NCNU_ROOM_MAP || {};

                const paths = Array.from(
                    viewer.querySelectorAll(
                        ".room-hotspot[data-hotspot]"
                    )
                );

                const path = paths.find(node =>
                    String(mapping[node.dataset.hotspot]) ===
                    String(room.id)
                );

                if (path &&
                    viewerImage.complete &&
                    viewerImage.naturalWidth > 0) {

                    // 呼叫原有教室資訊模組
                    viewer.dispatchEvent(
                        new CustomEvent("viewer-room-search", {
                            detail: {
                                id: String(room.id),
                                floor: Number(room.floor)
                            }
                        })
                    );

                    return;
                }

                if (Date.now() - started < 3000 &&
                    [2, 3, 4].includes(Number(room.floor))) {

                    setTimeout(locate, 80);

                } else {

                    // 沒有熱區的空間仍顯示完整資訊
                    viewer.dispatchEvent(
                        new CustomEvent("viewer-room-search", {
                            detail: {
                                id: String(room.id),
                                floor: Number(room.floor)
                            }
                        })
                    );
                }
            }

            requestAnimationFrame(locate);
        }

        
        /* ADVANCED-SEARCH-START */

        const advancedControls = document.createElement("div");

        advancedControls.className = "viewer-advanced-search";

        advancedControls.innerHTML = `
            <div class="advanced-search-field">
                <label for="advanced-room-type">
                    空間類型
                </label>
                <select id="advanced-room-type">
                    <option value="">全部類型</option>
                </select>
            </div>

            <div class="advanced-search-field">
                <label for="advanced-room-capacity">
                    容納人數
                </label>
                <select id="advanced-room-capacity">
                    <option value="">不限人數</option>
                    <option value="10">至少 10 人</option>
                    <option value="20">至少 20 人</option>
                    <option value="30">至少 30 人</option>
                    <option value="50">至少 50 人</option>
                    <option value="100">至少 100 人</option>
                    <option value="unknown">尚未提供</option>
                </select>
            </div>

            <div class="advanced-search-field advanced-full">
                <label for="advanced-room-description">
                    空間介紹
                </label>
                <input id="advanced-room-description"
                    type="search"
                    placeholder="輸入空間用途或介紹關鍵字">
            </div>

            <button type="button"
                class="advanced-search-reset advanced-full">
                清除全部搜尋條件
            </button>
        `;

        searchPanel.querySelector(".viewer-search-controls")
            .after(advancedControls);

        const advancedType = advancedControls.querySelector(
            "#advanced-room-type"
        );

        const advancedCapacity = advancedControls.querySelector(
            "#advanced-room-capacity"
        );

        const advancedDescription = advancedControls.querySelector(
            "#advanced-room-description"
        );

        searchInput.placeholder = "輸入空間編號、名稱或設備";

        // 取得有效容納人數
        function getSearchCapacity(room) {

            const value = String(room.capacity ?? "").trim();

            const match = value.match(
                /^(\d+)\s*(?:人|位|席|座位)?$/
            );

            return match ? Number(match[1]) : null;
        }

        // 自動讀取現有空間類型
        function refreshSearchTypes() {

            const selected = advancedType.value;

            const types = [...new Set(
                (window.classroomData || []).map(
                    room => String(room.type || "待確認")
                )
            )].sort((a, b) => a.localeCompare(b, "zh-TW"));

            advancedType.replaceChildren(
                new Option("全部類型", "")
            );

            types.forEach(type => {
                advancedType.add(new Option(type, type));
            });

            advancedType.value = types.includes(selected)
                ? selected : "";
        }

        // 進階條件交叉篩選
        function matchesAdvancedSearch(room) {

            const type = String(room.type || "待確認");

            if (advancedType.value &&
                type !== advancedType.value) {
                return false;
            }

            const capacity = getSearchCapacity(room);

            const required = advancedCapacity.value;

            if (required === "unknown") {

                if (capacity !== null) return false;

            } else if (required) {

                if (capacity === null ||
                    capacity < Number(required)) {
                    return false;
                }
            }

            const description = String(
                room.description || ""
            ).toLowerCase();

            const words = advancedDescription.value
                .trim().toLowerCase().split(/\s+/);

            return words.every(
                word => description.includes(word)
            );
        }

        advancedType.addEventListener(
            "change", renderSearch
        );

        advancedCapacity.addEventListener(
            "change", renderSearch
        );

        advancedDescription.addEventListener(
            "input", renderSearch
        );

        // 清除全部搜尋條件
        advancedControls.querySelector(
            ".advanced-search-reset"
        ).addEventListener("click", () => {

            searchInput.value = "";
            searchFloor.value = "";
            advancedType.value = "";
            advancedCapacity.value = "";
            advancedDescription.value = "";

            renderSearch();
            searchInput.focus();
        });

        refreshSearchTypes();

        /* ADVANCED-SEARCH-END */

        /* SEARCH-DISPLAY-START */

        let resultPage = 1;
        let pageSize = 10;
        let resultMode = "list";
        let currentResults = [];

        // 建立可折疊的進階搜尋區
        const searchFold = document.createElement("details");

        searchFold.className = "viewer-search-fold";

        const foldTitle = document.createElement("summary");

        foldTitle.textContent = "進階搜尋條件";

        advancedControls.before(searchFold);

        searchFold.append(foldTitle, advancedControls);

        // 預設收合，保留主要搜尋欄
        searchFold.open = false;

        // 搜尋結果顯示控制列
        const displayBar = document.createElement("div");

        displayBar.className = "search-display-bar";

        displayBar.innerHTML = `
            <div class="search-display-size">
                <label>每頁顯示
                    <select aria-label="每頁顯示筆數">
                        <option value="5">5 筆</option>
                        <option value="10" selected>10 筆</option>
                        <option value="20">20 筆</option>
                        <option value="50">50 筆</option>
                        <option value="100">100 筆</option>
                    </select>
                </label>
            </div>

            <div class="search-display-modes">
                <button type="button" data-mode="list">
                    條列
                </button>

                <button type="button" data-mode="table">
                    表格
                </button>

                <button type="button" data-mode="grid">
                    網格
                </button>
            </div>
        `;

        searchResults.before(displayBar);

        // 分頁控制
        const pagination = document.createElement("nav");

        pagination.className = "search-pagination";
        pagination.setAttribute("aria-label", "搜尋結果分頁");

        searchResults.after(pagination);

        function updateResultDisplay(rooms) {

            currentResults = rooms;

            const pages = Math.max(
                1, Math.ceil(rooms.length / pageSize)
            );

            resultPage = Math.min(
                pages, Math.max(1, resultPage)
            );

            const start = (resultPage - 1) * pageSize;

            const visible = rooms.slice(
                start, start + pageSize
            );

            searchResults.replaceChildren();

            searchResults.className =
                "viewer-search-results result-mode-" +
                resultMode;

            searchCount.textContent = rooms.length
                ? "共 " + rooms.length + " 筆空間，顯示第 " +
                  (start + 1) + "–" +
                  Math.min(start + pageSize, rooms.length) +
                  " 筆"
                : "共 0 筆空間";

            displayBar.querySelectorAll("[data-mode]")
                .forEach(button => {

                    const active =
                        button.dataset.mode === resultMode;

                    button.classList.toggle(
                        "is-active", active
                    );

                    button.setAttribute(
                        "aria-pressed", String(active)
                    );
                });

            function text(tag, value) {

                const node = document.createElement(tag);

                node.textContent = String(value ?? "");

                return node;
            }

            function roomName(room) {

                const id = String(room.id);

                const name = String(room.name || "空間");

                return name.startsWith(id)
                    ? name : id + " " + name;
            }

            function capacityText(room) {

                const n = getSearchCapacity(room);

                return n === null
                    ? "尚未提供"
                    : n + " 人";
            }

            if (!visible.length) {

                searchResults.append(
                    text("p", "找不到符合條件的空間")
                );

            } else if (resultMode === "table") {

                // 表格式顯示
                const table = document.createElement("table");

                table.className = "search-result-table";

                const head = table.createTHead()
                    .insertRow();

                [
                    "空間名稱",
                    "樓層",
                    "空間類型",
                    "容納人數",
                    "操作"
                ].forEach(label => {

                    const th = text("th", label);

                    th.scope = "col";

                    head.append(th);
                });

                const body = table.createTBody();

                visible.forEach(room => {

                    const row = body.insertRow();

                    [
                        roomName(room),
                        room.floor + "F",
                        room.type || "待確認",
                        capacityText(room)
                    ].forEach(value => {

                        row.insertCell().textContent = value;
                    });

                    const button = text("button", "查看");

                    button.type = "button";

                    button.onclick = () =>
                        locateSearchRoom(room);

                    row.insertCell().append(button);

                    row.onclick = event => {

                        if (!event.target.closest("button")) {
                            locateSearchRoom(room);
                        }
                    };
                });

                searchResults.append(table);

            } else {

                // 條列與無卡片式網格
                visible.forEach(room => {

                    const button =
                        document.createElement("button");

                    button.type = "button";

                    button.className =
                        "viewer-search-result";

                    const info =
                        document.createElement("div");

                    info.append(
                        text("strong", roomName(room)),
                        text(
                            "small",
                            room.floor + "F · " +
                            (room.type || "待確認")
                        ),
                        text(
                            "small",
                            "容納人數：" +
                            capacityText(room)
                        )
                    );

                    const link = text("span", "查看 ›");

                    link.className = "viewer-search-link";

                    button.append(info, link);

                    button.onclick = () =>
                        locateSearchRoom(room);

                    searchResults.append(button);
                });
            }

            // 建立分頁按鈕
            pagination.replaceChildren();

            function pageButton(label, target, disabled) {

                const button = text("button", label);

                button.type = "button";
                button.disabled = disabled;

                button.onclick = () => {

                    resultPage = target;

                    updateResultDisplay(currentResults);

                    displayBar.scrollIntoView({
                        block: "start",
                        behavior: "auto"
                    });
                };

                pagination.append(button);
            }

            pageButton("首頁", 1, resultPage === 1);

            pageButton(
                "‹",
                resultPage - 1,
                resultPage === 1
            );

            pagination.append(
                text("span", resultPage + " / " + pages)
            );

            pageButton(
                "›",
                resultPage + 1,
                resultPage === pages
            );

            pageButton(
                "末頁",
                pages,
                resultPage === pages
            );

            pagination.hidden = rooms.length === 0;
        }

        // 每頁顯示筆數
        displayBar.querySelector("select")
            .addEventListener("change", event => {

                pageSize = Number(event.target.value);

                resultPage = 1;

                updateResultDisplay(currentResults);
            });

        // 切換排版方式
        displayBar.addEventListener("click", event => {

            const button =
                event.target.closest("[data-mode]");

            if (!button) return;

            resultMode = button.dataset.mode;

            updateResultDisplay(currentResults);
        });

        // 搜尋條件變更時回到第一頁
        searchPanel.addEventListener("input", event => {

            if (!displayBar.contains(event.target)) {
                resultPage = 1;
            }

        }, true);

        searchPanel.addEventListener("change", event => {

            if (!displayBar.contains(event.target)) {
                resultPage = 1;
            }

        }, true);

        searchPanel.addEventListener("click", event => {

            if (event.target.closest(
                ".advanced-search-reset"
            )) {
                resultPage = 1;
            }

        }, true);

        /* SEARCH-DISPLAY-END */
function renderSearch() {

            const keyword = searchInput.value
                .trim().toLowerCase();

            const selectedFloor = searchFloor.value;

            const rooms = (window.classroomData || [])
                .filter(room => {

                    
                    if (!matchesAdvancedSearch(room)) return false;
if (selectedFloor &&
                        Number(room.floor) !==
                        Number(selectedFloor)) return false;

                    const content = [
                        room.id,
                        room.name,
                        room.type,
                        room.description,
                        room.floor + "F",
                        ...(room.equipment || [])
                    ].join(" ").toLowerCase();

                    return keyword.split(/\s+/)
                        .every(word => content.includes(word));
                })
                .sort((a, b) =>
                    Number(a.floor) - Number(b.floor) ||
                    String(a.id).localeCompare(
                        String(b.id), undefined,
                        { numeric: true }
                    )
                );

            updateResultDisplay(rooms);
        }


        function openSearch() {
            refreshSearchTypes();
++searchVersion;

            searchMode = true;

            stopAuto();

            viewer.classList.add("is-searching");

            searchPanel.hidden = false;

            viewer.querySelector("h3").textContent =
                "管理學院空間搜尋";

            floorNav.querySelectorAll("button")
                .forEach(button => {
                    button.classList.remove("is-active");
                    button.setAttribute("aria-pressed", "false");
                });

            searchTab.classList.add("is-active");
            searchTab.setAttribute("aria-pressed", "true");

            renderSearch();
        }

        searchTab.addEventListener("click", openSearch);

        searchInput.addEventListener("input", renderSearch);

        searchFloor.addEventListener("change", renderSearch);

        // 樓層與搜尋分頁循環切換
        floorNav.addEventListener("click", event => {

            const button = event.target.closest("button");

            if (!button || button === searchTab) return;

            if (button.dataset.step) {

                const step = Number(button.dataset.step);

                if (searchMode) {

                    event.stopImmediatePropagation();

                    closeSearch();

                    switchViewerFloor(step > 0 ? 1 : 5);

                } else if (
                    (viewerFloor === 1 && step < 0) ||
                    (viewerFloor === 5 && step > 0)
                ) {

                    event.stopImmediatePropagation();

                    openSearch();
                }

            } else if (button.dataset.viewFloor) {

                ++searchVersion;
                closeSearch();
            }

        }, true);

        // 每次開啟建築導覽，預設進入搜尋
        new MutationObserver(() => {

            if (!viewer.hidden) {
                closeSearch();
                switchViewerFloor(2);

            } else {

                ++searchVersion;
                closeSearch();
            }

        }).observe(viewer, {
            attributes: true,
            attributeFilter: ["hidden"]
        });

        /* VIEWER-SEARCH-END */
function openViewer() {

            // 首頁平面圖為一般內容，不鎖定背景
            stopAuto();

            viewer.hidden = false;

            viewer.removeAttribute("aria-modal");
            viewer.setAttribute("role", "region");

            document.body.style.overflow = "";

            switchViewerFloor(currentFloor || 2);

            requestAnimationFrame(applyTransform);
        }

function closeViewer() {

            // 嵌入式平面圖不需要關閉
            pointers.clear();
            previousDistance = 0;
            previousPoint = null;

            viewerCanvas.classList.remove("is-panning");
        }

image.addEventListener("click", function () {

            // 滑動後不誤觸開啟圖片

            if (Date.now() - lastSwipe < 350) {
                return;
            }

            openViewer();
        });

        image.addEventListener("keydown", function (event) {

            if (event.key === "Enter" ||
                event.key === " ") {

                event.preventDefault();

                openViewer();
            }
        });

        expandButton.addEventListener("click", openViewer);

        viewerClose.addEventListener("click", closeViewer);

        viewerImage.addEventListener("load", applyTransform);

        // ======================================
        // 手機雙指縮放及單指拖曳
        // ======================================

        function getDistance() {

            const points = Array.from(pointers.values());

            if (points.length < 2) {
                return 0;
            }

            return Math.hypot(
                points[0].x - points[1].x,
                points[0].y - points[1].y
            );
        }

                // 電腦：中鍵拖曳、左鍵選取教室
        // 手機：單指拖曳、雙指縮放

        viewerCanvas.addEventListener("pointerdown", function (event) {
                /* MIDDLE-MOUSE-START */

                if (event.pointerType === "mouse") {

                    if (event.button !== 1) {
                        return;
                    }

                    event.preventDefault();

                    viewerCanvas.classList.add("is-panning");
                }

                /* MIDDLE-MOUSE-END */


            if (event.pointerType === "mouse") {

                // 左鍵交由教室熱區處理
                if (event.button !== 1) return;

                // 禁止瀏覽器預設中鍵自動捲動
                event.preventDefault();

                viewerCanvas.classList.add("is-panning");
            }

            pointers.set(event.pointerId, {
                x: event.clientX,
                y: event.clientY
            });

            viewerCanvas.setPointerCapture(event.pointerId);

            previousDistance = getDistance();

            previousPoint = {
                x: event.clientX,
                y: event.clientY
            };
        });

        viewerCanvas.addEventListener("pointermove", function (event) {

            if (!pointers.has(event.pointerId)) return;

            if (event.pointerType === "mouse" &&
                !(event.buttons & 4)) {

                endPointer(event);
                return;
            }

            pointers.set(event.pointerId, {
                x: event.clientX,
                y: event.clientY
            });

            if (pointers.size >= 2) {

                const distance = getDistance();

                if (previousDistance > 0) {
                    setZoom(scale * distance / previousDistance);
                }

                previousDistance = distance;

            } else if (previousPoint && scale > 1) {

                offsetX += event.clientX - previousPoint.x;
                offsetY += event.clientY - previousPoint.y;

                applyTransform();
            }

            previousPoint = {
                x: event.clientX,
                y: event.clientY
            };
        });

        function endPointer(event) {
            viewerCanvas.classList.remove("is-panning");

            pointers.delete(event.pointerId);

            previousDistance = getDistance();

            previousPoint =
                Array.from(pointers.values())[0] || null;

            if (pointers.size === 0) {
                viewerCanvas.classList.remove("is-panning");
            }

            if (viewerCanvas.hasPointerCapture(event.pointerId)) {
                viewerCanvas.releasePointerCapture(event.pointerId);
            }
        }

        viewerCanvas.addEventListener("pointerup", endPointer);
        viewerCanvas.addEventListener("pointercancel", endPointer);
        viewerCanvas.addEventListener("lostpointercapture", endPointer);

        viewerCanvas.addEventListener("mousedown", function (event) {
            if (event.button === 1) event.preventDefault();
        });

        viewerCanvas.addEventListener("auxclick", function (event) {
            if (event.button === 1) event.preventDefault();
        });

        window.addEventListener("blur", function () {
            pointers.clear();
            previousPoint = null;
            previousDistance = 0;
            viewerCanvas.classList.remove("is-panning");
        });
        viewerCanvas.addEventListener("wheel", function (event) {

            event.preventDefault();

            const rect = viewerCanvas.getBoundingClientRect();

            const x = event.clientX -
                rect.left - rect.width / 2;

            const y = event.clientY -
                rect.top - rect.height / 2;

            const oldScale = scale;

            const nextScale = Math.max(
                1, Math.min(
                    5,
                    scale * (event.deltaY < 0 ? 1.12 : 1 / 1.12)
                )
            );

            const ratio = nextScale / oldScale;

            offsetX = x - (x - offsetX) * ratio;
            offsetY = y - (y - offsetY) * ratio;

            scale = nextScale;

            if (scale === 1) {
                offsetX = 0;
                offsetY = 0;
            }

            applyTransform();

        }, { passive: false });
viewer.querySelectorAll("[data-action]")
            .forEach(function (button) {

                button.addEventListener("click", function () {

                    switch (button.dataset.action) {

                        case "in":
                            setZoom(scale + .25);
                            break;

                        case "out":
                            setZoom(scale - .25);
                            break;

                        case "reset":
                            resetZoom();
                            break;
                    }
                });
            });

        // ======================================
        // 鍵盤操作及視窗調整
        // ======================================

        window.addEventListener("resize", function () {

            if (!viewer.hidden) {
                applyTransform();
            }
        });

        // 預設沿用建築目前選取的樓層

        const selected = layout.querySelector(
            ".floor-v5-quick button.is-active"
        );

        const initialFloor = selected
            ? Number(selected.dataset.floor)
            : 2;

        showFloor(initialFloor);

        // 預先載入已有的平面圖

        floors.forEach(function (floor) {

            if (floor.image) {

                const preload = new Image();

                preload.src = floor.image;
            }
        });

        console.info("平面圖輪播及手機觸控功能初始化完成");

        
        /* EMBEDDED-RUNTIME-START */

        const embeddedHeading =
            document.querySelector(".page-heading");

        if (embeddedHeading) {

            // 將平面圖放在主標題下方
            embeddedHeading.after(viewer);

            viewer.classList.add("inline-floor-viewer");

            document.body.classList.add(
                "direct-floorplan",
                "compact-building-guide"
            );

            viewer.removeAttribute("aria-modal");
            viewer.setAttribute("role", "region");
            viewer.setAttribute(
                "aria-label", "互動樓層平面圖"
            );

            // 不等待舊版輪播圖片載入
            stopAuto();

            viewer.hidden = false;

            closeSearch();
            switchViewerFloor(2);

            // 確保首頁及平面圖均可操作
            document.body.style.overflow = "";

            requestAnimationFrame(applyTransform);
        }

        /* EMBEDDED-RUNTIME-END */
return true;
    }

    // ==========================================
    // 等待既有建築導覽初始化
    // ==========================================

    function waitForBuilding() {

        if (initialize()) {
            return;
        }

        const observer = new MutationObserver(function () {

            if (initialize()) {
                observer.disconnect();
            }
        });

        observer.observe(document.body, {
            childList: true,
            subtree: true
        });

        setTimeout(function () {

            observer.disconnect();

            if (!document.getElementById("floor-carousel")) {

                console.error(
                    "輪播初始化失敗：找不到建築導覽區域"
                );
            }

        }, 10000);
    }

    if (document.readyState === "complete") {

        waitForBuilding();

    } else {

        window.addEventListener(
            "load",
            waitForBuilding,
            { once: true }
        );
    }

})();















