import '../../css/components/game-player-lobby.css';

const normalizeLobbyPlayer = (player, index) => ({
    id: player?.id || player?.participant_id || player?.participantId || index,
    name: player?.name || player?.nickname || 'Player',
    nickname: player?.nickname || player?.name || 'Player',
    avatar_url: player?.avatar_url || player?.avatarUrl || '',
});

window.gamePlayerLobby = (options = {}) => ({
    players: Array.isArray(options.players) ? options.players : [],
    emptyText: typeof options.emptyText === 'string' && options.emptyText.trim() !== ''
        ? options.emptyText
        : 'Waiting for players',
    cardWidth: 120,
    gap: 10,
    columns: 1,
    resizeObserver: null,
    get gridStyle() {
        const gridWidth = this.columns * this.cardWidth + Math.max(0, this.columns - 1) * this.gap;

        return [
            `--player-lobby-card-width:${this.cardWidth}px`,
            `--player-lobby-gap:${this.gap}px`,
            `--player-lobby-columns:${this.columns}`,
            `--player-lobby-grid-width:${gridWidth}px`,
        ].join(';');
    },
    init() {
        this.normalizePlayers();
        this.measure();

        this.resizeObserver = new ResizeObserver(() => {
            requestAnimationFrame(() => this.measure());
        });
        this.resizeObserver.observe(this.$refs.container);
    },
    normalizePlayers() {
        this.players = this.players.map((player, index) => normalizeLobbyPlayer(player, index));
    },
    measure() {
        const width = Math.max(0, this.$refs.container ? this.$refs.container.clientWidth : 0);

        if (!width) {
            return;
        }

        const nextCardWidth = Math.max(120, Math.min(180, width * 0.12));
        const nextGap = Math.max(10, Math.min(24, width * 0.015));
        let nextColumns = Math.floor(width / (nextCardWidth + nextGap));
        nextColumns = Math.max(1, Math.min(nextColumns, Math.max(1, this.players.length)));

        if (this.players.length >= 2 && this.players.length <= 4) {
            nextColumns = this.players.length;
        }

        if (width < 520) {
            nextColumns = Math.min(nextColumns, 2);
        }

        this.cardWidth = Math.round(nextCardWidth);
        this.gap = Math.round(nextGap);
        this.columns = nextColumns;
    },
    playerKey(player) {
        return player?.id || player?.participant_id || player?.participantId || player?.name;
    },
    playerInitials(player) {
        const name = String(player?.name || player?.nickname || 'P').trim();

        return name.slice(0, 2).toUpperCase();
    },
});
