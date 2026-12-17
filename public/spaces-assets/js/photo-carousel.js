function renderRoomPhotos(container, photos, name) {
    container.classList.add("room-photos");
    container.setAttribute("role", "group");
    container.setAttribute("aria-label", name + "實景照片");
    container.innerHTML = `
        <a target="_blank" rel="noopener noreferrer"><img></a>
        <div class="photo-controls">
            <button type="button" aria-label="上一張">‹</button>
            <span aria-live="polite"></span>
            <button type="button" aria-label="下一張">›</button>
        </div>`;
    const link = container.querySelector("a");
    const image = link.querySelector("img");
    const [prev, next] = container.querySelectorAll("button");
    const count = container.querySelector("span");
    const slides = photos.slice();
    let index = 0;

    function show(step) {
        index = (index + step + slides.length) % slides.length;
        link.href = image.src = slides[index];
        image.alt = name + " 實景照片 " + (index + 1);
        count.textContent = (index + 1) + " / " + slides.length;
        count.parentElement.hidden = slides.length < 2;
    }

    image.onerror = () => {
        slides.splice(index, 1);
        if (slides.length) show(0);
        else container.textContent = "照片暫時無法載入";
    };
    prev.onclick = () => show(-1);
    next.onclick = () => show(1);
    container.onkeydown = event => {
        if (!["ArrowLeft", "ArrowRight"].includes(event.key) || slides.length < 2) return;
        event.preventDefault();
        event.stopPropagation();
        show(event.key === "ArrowLeft" ? -1 : 1);
    };
    let start;
    link.ontouchstart = event => { start = event.touches[0]; };
    link.ontouchend = event => {
        const end = event.changedTouches[0];
        const dx = end.clientX - start.clientX;
        if (Math.abs(dx) > Math.max(40, Math.abs(end.clientY - start.clientY))) {
            show(dx < 0 ? 1 : -1);
        }
    };
    show(0);
}
