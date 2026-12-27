// SPDX-License-Identifier: BSD-2-Clause

import {statusValues} from '../alloy-status.js';

export default class Alloy extends BaseTableWidget {
    getMarkup() {
        return $('<div>').append(this.createTable('alloy-status-table', {headerPosition: 'left'}));
    }

    async onWidgetTick() {
        // The dashboard owns tick scheduling and error handling.
        if (document.hidden || this.closed) return;
        const state = await this.ajaxCall('/api/alloy/service/status');
        if (this.closed) return;
        if (typeof state?.process !== 'string') throw new Error('Alloy status unavailable');
        const values = statusValues(state, this.translations);
        // BaseTableWidget accepts HTML fragments. Escape both translations and displayed values.
        const escape = text => $('<span>').text(text).html();
        const rows = ['process', 'ready', 'health', 'mode', 'fleet', 'delivery', 'revisions']
            .map(key => [escape(this.translations[key]), escape(values[key])]);
        if (this.dataChanged('alloy-status', rows)) this.updateTable('alloy-status-table', rows);
    }

    onWidgetClose() {
        this.closed = true;
        super.onWidgetClose();
    }
}
