        </main>
    </div>
</div>

<script>
(() => {
    const sidebar = document.getElementById('sidebar');
    const backdrop = document.getElementById('sidebarBackdrop');
    const openBtn = document.getElementById('menuToggle');
    const closeBtn = document.getElementById('sidebarClose');

    const close = () => {
        sidebar?.classList.remove('is-open');
        backdrop?.classList.remove('is-open');
    };
    openBtn?.addEventListener('click', () => {
        sidebar?.classList.add('is-open');
        backdrop?.classList.add('is-open');
    });
    closeBtn?.addEventListener('click', close);
    backdrop?.addEventListener('click', close);
})();
</script>
<?= $extraScripts ?? '' ?>
</body>
</html>
