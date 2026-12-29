import { Controller } from '@hotwired/stimulus';

export default class extends Controller {
    static targets = ['packageInput', 'rowTotal', 'grandTotal'];

    connect() {
        this.calculate();
        // The browser can not show its message at a field inside the collapsed one-time items
        this.element.addEventListener('invalid', this.reveal, true);
    }

    disconnect() {
        this.element.removeEventListener('invalid', this.reveal, true);
    }

    reveal(event) {
        event.target.closest('.hidden')?.classList.remove('hidden');
    }

    // The same rule is in RecurringOrderAmount.php
    parseAmount(input) {
        const value = input.value.trim();
        const isPackage = !input.name.endsWith('[other]');
        const isValid = value === '' || (isPackage ? /^\d{1,6}$/ : /^(\d{1,6}([.,]\d*)?|[.,]\d+)$/).test(value);

        input.setCustomValidity(isValid ? '' : (isPackage ? 'Zadejte celý počet balení, například 2.' : 'Zadejte číslo, například 2 nebo 1,5.'));

        return isValid ? parseFloat(value.replace(',', '.')) || 0 : 0;
    }

    calculate() {
        let grandTotal = 0;

        // Find each table row that has a rowTotal target
        this.element.querySelectorAll('tr').forEach((row) => {
            const rowTotalEl = row.querySelector('[data-weight-calculator-target="rowTotal"]');
            if (!rowTotalEl) return; // skip header/footer rows

            let rowSum = 0;
            // Sum package-based weight within this row
            row.querySelectorAll('[data-weight-calculator-target="packageInput"]').forEach((input) => {
                const count = this.parseAmount(input);
                const pkgWeight = parseFloat(input.dataset.packageWeight) || 0;
                rowSum += count * pkgWeight;
            });

            // Dynamically add/remove classes based on weight
            this.updateRowClass(row, rowSum);

            // Update row total display
            rowTotalEl.textContent = `${rowSum.toFixed(2)} kg`;
            grandTotal += rowSum;
        });

        // Update the grand total
        this.grandTotalTarget.textContent = `${grandTotal.toFixed(2)} kg`;
    }

    updateRowClass(row, weight) {
        const table = row.closest('table');
        const isExtraTable = table.closest('.card.border-warning') !== null;
        const className = isExtraTable ? 'table-warning' : 'table-primary';

        if (weight > 0) {
            row.classList.add(className);
        } else {
            row.classList.remove(className);
        }
    }
}
