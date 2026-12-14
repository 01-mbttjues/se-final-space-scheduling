document.addEventListener("DOMContentLoaded", function () {

    // 建立建築導覽區
    const buildingSection =
        document.getElementById("building-section");

    if (buildingSection) {

        const buildingImage =
            document.getElementById("building-image");

        const buildingCaption =
            document.getElementById("building-caption");

        const imageTabs =
            document.querySelectorAll("[data-building-image]");

        // 建築圖片切換
        const buildingImages = {

            exterior: {
                src: "images/building/building.svg",
                caption: "管院建築外觀｜斜俯視角"
            },

            group: {
                src: "images/building/group1.svg",
                caption: "管院補充導覽圖"
            }

        };

        imageTabs.forEach(function (button) {

            button.addEventListener("click", function () {

                const key = button.dataset.buildingImage;

                const selected = buildingImages[key];

                if (!selected) {
                    return;
                }

                buildingImage.src = selected.src;

                buildingImage.alt = selected.caption;

                buildingCaption.textContent =
                    selected.caption;

                imageTabs.forEach(function (item) {

                    const active = item === button;

                    item.classList.toggle("active", active);

                    item.setAttribute(
                        "aria-pressed",
                        String(active)
                    );

                });

            });

        });

        // 圖片載入失敗提示
        buildingImage.addEventListener("error", function () {

            buildingCaption.textContent =
                "圖片無法載入，請確認 SVG 檔案路徑。";

        });

    }

    // ==================================================
    // 樓層平面圖頁面
    // ==================================================

    const floorMap =
        document.getElementById("floorplan-map");

    if (floorMap) {

        const floorImage =
            document.getElementById("floorplan-image");

        const floorButtons =
            document.getElementById("floor-buttons");

        const markers =
            document.getElementById("map-markers");

        const note =
            document.getElementById("floorplan-note");

        // 建立原始 SVG 開啟連結
        const openLink = document.createElement("a");

        openLink.className = "svg-open-link";

        openLink.textContent = "開啟原始 SVG 平面圖";

        openLink.target = "_blank";

        openLink.rel = "noopener noreferrer";

        openLink.hidden = true;

        note.after(openLink);

        // 依據目前樓層更新 SVG 狀態
        function updateSvgFloor() {

            const activeButton =
                floorButtons.querySelector(".active");

            if (!activeButton) {
                return;
            }

            const floor =
                Number(activeButton.dataset.floor);

            const status =
                window.svgFloorplanStatus?.[floor];

            const data =
                window.floorplanData?.[floor];

            const unverified =
                Boolean(status && !status.verified);

            // 正式座標尚未校正前，
            // 隱藏原有示範位置標記
            markers.hidden = unverified;

            if (unverified) {

                note.textContent = status.message;

                note.classList.add("svg-map-notice");

            } else {

                note.classList.remove("svg-map-notice");

            }

            // 提供原始 SVG 圖片開啟功能
            if (data && data.image &&
                data.image.toLowerCase().endsWith(".svg")) {

                openLink.href = data.image;

                openLink.hidden = false;

            } else {

                openLink.hidden = true;

                openLink.removeAttribute("href");

            }

        }

        // 樓層切換後更新顯示狀態
        floorButtons.addEventListener(
            "click",
            updateSvgFloor
        );

        floorImage.addEventListener(
            "load",
            updateSvgFloor
        );

        // 初始樓層
        updateSvgFloor();

    }

    // ==================================================
    // 教室詳細資訊頁面
    // ==================================================

    const locationMarker =
        document.getElementById("location-marker");

    if (locationMarker) {

        const params =
            new URLSearchParams(window.location.search);

        const room =
            window.getClassroom(params.get("id"));

        if (!room) {
            return;
        }

        const status =
            window.svgFloorplanStatus?.[room.floor];

        const locationNote =
            document.getElementById("location-note");

        const locationImage =
            document.getElementById("location-image");

        // 尚未確認座標時不顯示錯誤位置
        function updateLocation() {

            if (status && !status.verified) {

                locationMarker.hidden = true;

                locationNote.textContent =
                    "已加入樓層平面圖，但此教室的實際位置尚待確認。";

                locationNote.classList.add(
                    "svg-map-notice"
                );

            }

        }

        if (locationImage) {

            locationImage.addEventListener(
                "load",
                updateLocation
            );

        }

        updateLocation();

    }

});
