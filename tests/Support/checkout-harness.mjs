// Runs the checkout form's own orderPayment() component (the file the
// browser loads) outside a browser, for CheckoutTotalsMatchServerTest:
// stdin = { config, selections, tendered }, stdout = what the cashier would
// see — the estimated total, what "Fill" puts in, whether Confirm Payment is
// blocked — plus the discounts[] rows the form would post.
import { readFileSync } from 'node:fs';
import { orderPayment } from '../../resources/js/lib/order-payment.js';

const input = JSON.parse(readFileSync(0, 'utf8'));
const form = orderPayment(input.config);

const skipped = [];
for (const [ruleId, selection] of Object.entries(input.selections)) {
    const rule = form.rules.find((r) => String(r.id) === String(ruleId));
    if (form.isDisabled(rule)) {
        skipped.push(rule.code);
        continue;
    }
    form.selections[ruleId] = selection;
}

const total = form.estimatedTotalDue;

// "Fill": the cashier lets the form put in what's due.
form.fillRemaining(0);
const fill = form.payments[0].amount;
const blockedAfterFill = form.insufficientAmount;

// Cash tendered (e.g. ₱4,000) — Amount Applied derives from it.
form.payments[0].tendered = String(input.tendered);
form.onTenderedInput(0);
const appliedFromTender = form.payments[0].amount;
const blockedAfterTender = form.insufficientAmount;

const discounts = form.discountRows.map((row) => {
    const out = {
        rule_id: row.rule.id,
        entered_value: row.rule.isCustom ? row.sel.enteredValue : '',
        qualified_name: row.rule.requiresId ? row.person.qualifiedName : '',
        id_number: row.rule.requiresId ? row.person.idNumber : '',
        reason: row.sel.reason,
        total_persons: row.rule.scope === 'per_person' ? row.sel.totalPersons : '',
        eligible_amount: row.rule.scope === 'eligible_items' && row.person.eligMode === 'amount' ? row.person.eligibleAmount : '',
    };
    if (row.rule.scope === 'eligible_items' && row.person.eligMode === 'items') out.item_ids = row.person.itemIds;
    return out;
});

process.stdout.write(JSON.stringify({ total, fill, blockedAfterFill, appliedFromTender, blockedAfterTender, discounts, skipped, statutoryProblem: form.statutoryProblem }));
