(() => {
    const loadingStatus = document.querySelector("[data-log1-loading]");
    if (!loadingStatus) return;

    const showLoading = () => {
        loadingStatus.textContent = "Loading LOG 1 deliveries…";
    };

    document.addEventListener("click", (event) => {
        const link = event.target.closest("a");
        if (!link?.closest("[data-log1-navigation]")) return;
        if (event.defaultPrevented || event.button !== 0 || event.ctrlKey ||
            event.metaKey || event.shiftKey || event.altKey) return;

        showLoading();
    });

    document.querySelector("[data-log1-page-size]")?.addEventListener("submit", showLoading);

    window.addEventListener("pageshow", () => {
        loadingStatus.textContent = "";
    });
})();
