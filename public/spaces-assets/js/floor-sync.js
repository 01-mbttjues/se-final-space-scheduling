(async function () {

    "use strict";

    // 所有樓層統一使用此資料來源

    const floors = [
        { number: 5, name: "五樓", image: "" },
        {
            number: 4,
            name: "四樓",
            image: "images/floorplans/floor4.svg"
        },
        {
            number: 3,
            name: "三樓",
            image: "images/floorplans/floor3.svg"
        },
        {
            number: 2,
            name: "二樓",
            image: "images/floorplans/floor2.svg"
        },
        { number: 1, name: "一樓", image: "" }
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

    function initialize() {

        const section =
            document.getElementById("building-section");

        if (!section) {
            console.error("找不到 building-section");
            return;
        }

        if (section.querySelector(".floor-sync-layout")) {
            return;
        }

        if (!window.NCNU_NATIVE_BUILDING) {
            console.error("缺少五層樓原始建築資料");
            return;
        }

        // 解碼原始 SVG，直接嵌入網頁 DOM

        const bytes = Uint8Array.from(
            atob(window.NCNU_NATIVE_BUILDING),
            character => character.charCodeAt(0)
        );

        const svgText = new TextDecoder("utf-8")
            .decode(bytes);

        const parsed = new DOMParser().parseFromString(
            svgText,
            "image/svg+xml"
        );

        if (parsed.querySelector("parsererror")) {
            console.error("建築 SVG 解析失敗");
            return;
        }

        const buildingSvg = document.importNode(
            parsed.documentElement,
            true
        );

        const groups = Array.from(
            buildingSvg.querySelectorAll(
                "[data-native-floor]"
            )
        );

        // 驗證每一層樓皆具有唯一圖層

        const valid = [1, 2, 3, 4, 5].every(number =>
            groups.filter(group =>
                Number(group.dataset.nativeFloor) === number
            ).length === 1
        );

        if (!valid || groups.length !== 5) {
            console.error("五層樓圖層驗證失敗");
            return;
        }

        // ==========================================
        // 建立統一的互動介面
        // ==========================================

        const layout = document.createElement("div");

        layout.className = "floor-sync-layout";

        layout.innerHTML = `
            <div class="floor-sync-stage">

                <div class="floor-sync-building"></div>

                <div class="floor-v5-quick"
                     aria-label="樓層快捷按鈕">
                </div>

            </div>

            <div class="floor-sync-side">

                <div class="floor-v5-list"
                     aria-label="樓層列表">
                </div>

                <section class="floor-v5-preview">

                    <div class="floor-v5-preview-header">

                        <span class="floor-v5-preview-badge">
                            3F
                        </span>

                        <h3 class="floor-v5-preview-title">
                            三樓平面圖
                        </h3>

                    </div>

                    <div class="floor-v5-preview-canvas">
                        <img alt="樓層平面圖" hidden>
                    </div>

                    <p class="floor-sync-status"
                       aria-live="polite"></p>

                    <a class="floor-v5-preview-open"
                       href="/?page=spaces-floorplan&amp;floor=3">
                        查看完整平面圖
                    </a>

                </section>

            </div>
        `;

        const building = layout.querySelector(
            ".floor-sync-building"
        );

        const quick = layout.querySelector(
            ".floor-v5-quick"
        );

        const list = layout.querySelector(
            ".floor-v5-list"
        );

        const image = layout.querySelector(
            ".floor-v5-preview-canvas img"
        );

        const badge = layout.querySelector(
            ".floor-v5-preview-badge"
        );

        const title = layout.querySelector(
            ".floor-v5-preview-title"
        );

        const status = layout.querySelector(
            ".floor-sync-status"
        );

        const open = layout.querySelector(
            ".floor-v5-preview-open"
        );

        building.appendChild(buildingSvg);

        // ==========================================
        // 統一樓層狀態
        // ==========================================

        let activeFloor = null;
        let imageVersion = 0;

        function showFloor(number) {

            number = Number(number);

            const floor = floors.find(
                item => item.number === number
            );

            if (!floor || activeFloor === number) {
                return;
            }

            activeFloor = number;

            // 1. 同步原始建築樓層

            groups.forEach(group => {

                const selected =
                    Number(group.dataset.nativeFloor) === number;

                group.classList.toggle(
                    "floor-sync-active",
                    selected
                );

                group.setAttribute(
                    "aria-pressed",
                    String(selected)
                );
            });

            // 2. 同步快捷按鈕

            quick.querySelectorAll("[data-floor]")
                .forEach(button => {

                    const selected =
                        Number(button.dataset.floor) === number;

                    button.classList.toggle(
                        "is-active",
                        selected
                    );

                    button.setAttribute(
                        "aria-pressed",
                        String(selected)
                    );
                });

            // 3. 同步右側樓層列表

            list.querySelectorAll("[data-floor]")
                .forEach(link => {

                    const selected =
                        Number(link.dataset.floor) === number;

                    link.classList.toggle(
                        "is-active",
                        selected
                    );

                    if (selected) {
                        link.setAttribute(
                            "aria-current",
                            "true"
                        );
                    } else {
                        link.removeAttribute("aria-current");
                    }
                });

            // 4. 同步預覽標題

            badge.textContent = number + "F";

            title.textContent = floor.name + "平面圖";

            open.href =
                "/?page=spaces-floorplan&floor=" + number;

            // 5. 同步原始平面圖

            const version = ++imageVersion;

            image.hidden = true;
            image.removeAttribute("src");
            status.textContent = "";

            if (floor.image) {

                // 防止快速移動滑鼠時載入錯誤圖片

                const preload = new Image();

                preload.onload = function () {

                    if (version !== imageVersion) {
                        return;
                    }

                    image.src = floor.image;
                    image.alt = floor.name + "原始平面圖";
                    image.hidden = false;
                };

                preload.onerror = function () {

                    if (version !== imageVersion) {
                        return;
                    }

                    status.textContent =
                        "平面圖載入失敗：" + floor.image;
                };

                preload.src = floor.image;
            }

            // 1F、5F 不載入任何示意圖片

            console.info("目前互動樓層：" + number + "F");
        }

        // ==========================================
        // 建立快捷按鈕及右側樓層列表
        // ==========================================

        floors.forEach(floor => {

            const button = document.createElement("button");

            button.type = "button";
            button.dataset.floor = floor.number;
            button.textContent = floor.number + "F";

            button.setAttribute(
                "aria-label",
                "預覽" + floor.name
            );

            button.addEventListener(
                "pointerenter",
                () => showFloor(floor.number)
            );

            button.addEventListener(
                "focus",
                () => showFloor(floor.number)
            );

            button.addEventListener(
                "click",
                () => showFloor(floor.number)
            );

            quick.appendChild(button);

            const link = document.createElement("a");

            link.className = "floor-v5-link";

            link.dataset.floor = floor.number;

            link.href =
                "/?page=spaces-floorplan&floor=" + floor.number;

            link.innerHTML = `
                <span class="floor-v5-number">
                    ${floor.number}F
                </span>

                <span class="floor-v5-text">

                    <strong>
                        ${floor.name}平面圖
                    </strong>

                    <small>
                        ${floor.image
                            ? "SVG 平面圖"
                            : "尚未提供平面圖"}
                    </small>

                </span>

                <span aria-hidden="true">›</span>
            `;

            link.addEventListener(
                "pointerenter",
                () => showFloor(floor.number)
            );

            link.addEventListener(
                "focus",
                () => showFloor(floor.number)
            );

            list.appendChild(link);

            // 預先載入平面圖

            if (floor.image) {
                const preload = new Image();
                preload.src = floor.image;
            }
        });

        // ==========================================
        // 建築物本身的雙向連動
        // ==========================================

        function getBuildingFloor(event) {

            // 從實際滑鼠命中的原始圖形取得樓層
            // 不使用畫面座標或矩形位置估算

            const target = event.target;

            if (!(target instanceof Element)) {
                return null;
            }

            const shape = target.closest(
                "[data-native-floor-shape]"
            );

            if (shape && building.contains(shape)) {

                return Number(
                    shape.getAttribute(
                        "data-native-floor-shape"
                    )
                );
            }

            const group = target.closest(
                "[data-native-floor]"
            );

            if (group && building.contains(group)) {
                return Number(group.dataset.nativeFloor);
            }

            return null;
        }

        // 滑鼠移動至原始建築樓層

        building.addEventListener(
            "pointermove",
            function (event) {

                const floor = getBuildingFloor(event);

                if (floor !== null) {
                    showFloor(floor);
                }
            }
        );

        // 點擊建築樓層或手機觸控

        building.addEventListener(
            "click",
            function (event) {

                const floor = getBuildingFloor(event);

                if (floor !== null) {
                    showFloor(floor);
                }
            }
        );

        // 支援鍵盤操作

        groups.forEach(group => {

            const floor = Number(
                group.dataset.nativeFloor
            );

            group.addEventListener("focus", function () {
                showFloor(floor);
            });

            group.addEventListener(
                "keydown",
                function (event) {

                    if (event.key === "Enter" ||
                        event.key === " ") {

                        event.preventDefault();
                        showFloor(floor);
                    }
                }
            );
        });

        // ==========================================
        // 停用舊版建築互動介面
        // ==========================================

        const oldSelectors = [
            ".floor-v5-list",
            ".floor-v5-quick",
            ".floor-v5-preview",
            ".five-floor-list",
            ".building-floor-link",
            ".building-overlay-floor",
            "#native-floor-preview",
            "#native-building-svg",
            ".native-building-svg",
            "img[src*='building.svg']",
            "img[src*='building-interactive.svg']",
            "object[data*='building.svg']"
        ];

        section.querySelectorAll(
            oldSelectors.join(",")
        ).forEach(element => {

            element.hidden = true;

            element.style.setProperty(
                "display",
                "none",
                "important"
            );
        });

        // 插入新的完整互動區域
        // 不移除其他教室查詢功能

        section.appendChild(layout);

        // 預設選擇三樓

        showFloor(3);

        console.info(
            "五層樓建築雙向連動初始化完成"
        );
    }

    if (document.readyState === "complete") {

        initialize();

    } else {

        window.addEventListener(
            "load",
            initialize,
            { once: true }
        );
    }

})();
