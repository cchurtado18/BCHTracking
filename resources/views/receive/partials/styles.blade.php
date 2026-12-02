<style>
.rcv-page {
    --rcv-blue: #1D4ED8; --rcv-green: #15803D; --rcv-orange: #C2410C; --rcv-red: #B91C1C;
    --rcv-ink: #0F172A; --rcv-muted: #64748B; --rcv-line: #E2E8F0; --rcv-navy: #0A2D6F;
    max-width: 30rem; margin: 0 auto; padding: 0.25rem 0 calc(5.5rem + env(safe-area-inset-bottom));
    color: var(--rcv-ink);
}
.rcv-hello { margin: 0.25rem 0 0; font-size: 1.35rem; font-weight: 800; }
.rcv-today { margin: 0.15rem 0 1rem; color: var(--rcv-muted); font-weight: 600; }
.rcv-today strong { color: var(--rcv-ink); }
.rcv-primary {
    display: flex; align-items: center; justify-content: center; gap: 0.5rem; width: 100%;
    padding: 1rem; border: 0; border-radius: 1rem; background: var(--rcv-navy); color: #fff;
    font-size: 1.1rem; font-weight: 800; text-decoration: none; cursor: pointer;
}
.rcv-primary:disabled { opacity: 0.5; cursor: not-allowed; }
.rcv-dest {
    display: flex; align-items: center; gap: 0.85rem; margin-top: 0.75rem; padding: 0.95rem 1rem;
    border: 1px solid var(--rcv-line); border-radius: 1rem; background: #fff; color: inherit; text-decoration: none;
}
.rcv-dest-icon {
    flex: 0 0 2.6rem; height: 2.6rem; display: inline-flex; align-items: center; justify-content: center;
    border-radius: 0.8rem; background: #EAF1FC; color: var(--rcv-blue);
}
.rcv-dest--sea .rcv-dest-icon { background: #E8F6EE; color: var(--rcv-green); }
.rcv-dest-body { min-width: 0; flex: 1; }
.rcv-dest-title { margin: 0; font-weight: 800; }
.rcv-dest-meta { margin: 0.1rem 0 0; color: var(--rcv-muted); font-size: 0.88rem; font-weight: 600; }
.rcv-dest-count { font-size: 1.35rem; font-weight: 800; }
.rcv-dest.is-missing { border-color: #FCA5A5; background: #FEF2F2; }
.rcv-dest.is-missing .rcv-dest-meta { color: var(--rcv-red); }
.rcv-section-title { margin: 1.25rem 0 0.5rem; font-size: 0.8rem; font-weight: 800; color: var(--rcv-muted); text-transform: uppercase; letter-spacing: 0.05em; }
.rcv-recent { list-style: none; margin: 0; padding: 0; border: 1px solid var(--rcv-line); border-radius: 1rem; background: #fff; overflow: hidden; }
.rcv-recent li + li { border-top: 1px solid var(--rcv-line); }
.rcv-recent a { display: flex; align-items: center; gap: 0.6rem; padding: 0.7rem 0.9rem; color: inherit; text-decoration: none; }
.rcv-recent-code { flex: 1; min-width: 0; font-family: ui-monospace, monospace; font-weight: 700; font-size: 0.85rem; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
.rcv-recent-time { color: var(--rcv-muted); font-size: 0.78rem; white-space: nowrap; }
.rcv-recent-empty { padding: 0.9rem; color: var(--rcv-muted); text-align: center; }
.rcv-tag { display: inline-flex; padding: 0.15rem 0.5rem; border-radius: 999px; font-size: 0.7rem; font-weight: 800; white-space: nowrap; color: #fff; background: #94A3B8; }
.rcv-tag--AIR_SACK { background: var(--rcv-blue); }
.rcv-tag--E_CONTAINER { background: var(--rcv-green); }
.rcv-tag--LOOSE { background: var(--rcv-orange); }

.rcv-nav {
    position: fixed; left: 0; right: 0; bottom: 0; z-index: 60; display: flex;
    background: #fff; border-top: 1px solid var(--rcv-line); padding-bottom: env(safe-area-inset-bottom);
}
.rcv-nav a, .rcv-nav button {
    flex: 1; display: flex; flex-direction: column; align-items: center; gap: 0.15rem; padding: 0.55rem 0 0.5rem;
    border: 0; background: none; color: #64748B; font-size: 0.72rem; font-weight: 700; text-decoration: none; cursor: pointer;
}
.rcv-nav .is-active { color: var(--rcv-navy); }
.rcv-desktop-only { display: none; }
@media (min-width: 768px) {
    .rcv-desktop-only { display: block; }
    span.rcv-desktop-only { display: inline; }
    .rcv-mobile-only { display: none !important; }
    .rcv-nav { display: none; }
    .rcv-page { max-width: none; padding-bottom: 1.5rem; }
    .rcv-dest-grid { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 0.75rem; }
    .rcv-dest-grid .rcv-dest { margin-top: 0; }
}
</style>
