function enablePanoramaExpansion(container, viewer) {
    const expand = document.createElement("button");
    expand.type = "button";
    expand.className = "panorama-expand";
    expand.textContent = "放大瀏覽";
    expand.setAttribute("aria-haspopup", "dialog");
    container.before(expand);

    expand.onclick = () => {
        const dialog = document.createElement("dialog");
        dialog.className = "panorama-dialog";
        dialog.setAttribute("aria-label", "360° 環景導覽");
        const close = document.createElement("button");
        close.type = "button";
        close.textContent = "關閉 ×";
        close.onclick = () => dialog.close();
        dialog.append(close, container);
        document.body.append(dialog);
        dialog.onclose = () => {
            expand.after(container);
            dialog.remove();
            viewer.resize();
            expand.focus({ preventScroll: true });
        };
        dialog.showModal();
        viewer.resize();
    };
    viewer.on("error", () => {
        const dialog = container.closest("dialog.panorama-dialog");
        if (dialog) dialog.close();
        expand.hidden = true;
    });
}
