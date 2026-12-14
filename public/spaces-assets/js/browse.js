document.addEventListener("DOMContentLoaded", function () {

    const classrooms = window.classroomData;

    const keywordInput = document.getElementById("keyword");
    const floorFilter = document.getElementById("floor-filter");
    const typeFilter = document.getElementById("type-filter");

    const classroomGrid = document.getElementById("classroom-grid");
    const resultCount = document.getElementById("result-count");
    const emptyState = document.getElementById("empty-state");

    // 建立文字元素，避免直接插入未驗證的 HTML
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

    // 自動產生樓層篩選選項
    const floors = [...new Set(
        classrooms.map(room => room.floor)
    )].filter(Number.isInteger).sort((a, b) => a - b);

    floors.forEach(function (floor) {

        const option = document.createElement("option");

        option.value = floor;
        option.textContent = floor === -1 ? "B1 地下室" : floor + " 樓";

        floorFilter.appendChild(option);

    });

    // 自動產生空間類型選項
    const types = [...new Set(
        classrooms.map(room => room.type)
    )];

    types.forEach(function (type) {

        const option = document.createElement("option");

        option.value = type;
        option.textContent = type;

        typeFilter.appendChild(option);

    });

    // 建立單一教室卡片
    function createClassroomCard(room) {

        const card = createElement(
            "article",
            "classroom-card"
        );

        const cover = createElement(
            "div",
            "classroom-cover"
        );

        // 若無正式照片，顯示提示文字
        if (room.photos.length > 0) {

            const image = document.createElement("img");

            image.src = room.photos[0];
            image.alt = room.name + "實景照片";
            image.loading = "lazy";

            image.addEventListener("error", function () {
                cover.textContent = "照片尚未提供或無法載入";
            });

            cover.appendChild(image);

        } else {

            cover.textContent = "尚未提供教室照片";

        }

        const content = createElement(
            "div",
            "classroom-card-content"
        );

        const code = createElement(
            "span",
            "room-code",
            room.id
        );

        const name = createElement(
            "h3",
            "",
            room.name
        );

        const meta = createElement(
            "div",
            "room-meta"
        );

        [
            room.floor === null || room.floor === undefined
                ? (room.locationText || "樓層未提供")
                : (room.building ? room.building + " " : "") +
                    (room.floor === -1 ? "B1" : room.floor + " 樓"),
            room.type,
            typeof room.capacity === "number" ? room.capacity + " 人" : room.capacity
        ].forEach(function (text) {

            meta.appendChild(
                createElement("span", "", text)
            );

        });

        const description = createElement(
            "p",
            "room-description",
            room.description
        );

        const link = createElement(
            "a",
            "space-button",
            "查看教室詳細資訊"
        );

        link.href = "/?page=spaces-classroom&id=" +
            encodeURIComponent(room.id);

        content.append(
            code,
            name,
            meta,
            description,
            link
        );

        card.append(cover, content);

        return card;
    }

    // 顯示教室列表
    function renderClassrooms(data) {

        classroomGrid.replaceChildren();

        resultCount.textContent =
            "共找到 " + data.length + " 個空間";

        emptyState.hidden = data.length !== 0;

        data.forEach(function (room) {

            classroomGrid.appendChild(
                createClassroomCard(room)
            );

        });

    }

    // 執行搜尋與篩選
    function searchClassrooms() {

        const keyword = keywordInput.value
            .trim()
            .toLowerCase();

        const floor = floorFilter.value;
        const type = typeFilter.value;

        const results = classrooms.filter(function (room) {

            const keywordMatched =
                room.id.toLowerCase().includes(keyword) ||
                room.name.toLowerCase().includes(keyword);

            const floorMatched =
                floor === "" ||
                String(room.floor) === floor;

            const typeMatched =
                type === "" ||
                room.type === type;

            return keywordMatched &&
                   floorMatched &&
                   typeMatched;

        });

        renderClassrooms(results);

    }

    // 清除搜尋條件
    function resetFilters() {

        keywordInput.value = "";
        floorFilter.value = "";
        typeFilter.value = "";

        renderClassrooms(classrooms);

    }

    // 搜尋按鈕
    document.getElementById("search-form")
        .addEventListener("submit", function (event) {

            event.preventDefault();

            searchClassrooms();

        });

    // 即時搜尋與篩選
    keywordInput.addEventListener("input", searchClassrooms);
    floorFilter.addEventListener("change", searchClassrooms);
    typeFilter.addEventListener("change", searchClassrooms);

    // 清除條件按鈕
    document.getElementById("reset-filter")
        .addEventListener("click", resetFilters);

    document.getElementById("empty-reset")
        .addEventListener("click", resetFilters);

    // 初始載入全部教室
    renderClassrooms(classrooms);

});
