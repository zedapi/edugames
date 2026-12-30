export class ChipShelf {
    constructor({ width, height, line, gap, marker }) {
        this.width = width;
        this.gap = gap;
        this.marker = marker;
        this.rows = Math.max(0, Math.floor((height + gap) / (line + gap)));
        this.placed = new Map();
        this.hidden = [];
        this.marked = false;
    }

    add(id, width) {
        const wide = Math.min(width, this.width);

        for (;;) {
            const spot = this.free(wide);

            if (spot) {
                this.placed.set(id, { ...spot, width: wide });

                return;
            }

            if (! this.placed.size) {
                if (! this.marked) {
                    this.hidden.push([id, width]);

                    return;
                }

                this.marked = false;
            } else {
                this.hide(this.placed.keys().next().value);
                if (! this.marked) this.mark();
            }
        }
    }

    hide(id) {
        this.hidden.push([id, this.placed.get(id).width]);
        this.placed.delete(id);
    }

    mark() {
        [...this.placed].filter(([, { row, x }]) => row === 0 && x < this.marker + this.gap).forEach(([id]) => this.hide(id));
        this.marked = true;
    }

    free(width) {
        for (let row = 0; row < this.rows; row += 1) {
            const taken = [...this.placed.values()].filter((spot) => spot.row === row).sort((a, b) => a.x - b.x);
            let x = row === 0 && this.marked ? this.marker + this.gap : 0;

            for (const spot of taken) {
                if (spot.x - this.gap >= x + width) break;

                x = Math.max(x, spot.x + spot.width + this.gap);
            }

            if (x + width <= this.width) return { row, x };
        }

        return null;
    }
}
