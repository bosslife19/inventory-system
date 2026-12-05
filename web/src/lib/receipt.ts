import { formatNaira, formatQty } from './format'
import { paymentLabel } from './pos-queries'
import type { Sale } from './types'

const dateTime = new Intl.DateTimeFormat('en-GB', {
  day: 'numeric',
  month: 'short',
  year: 'numeric',
  hour: '2-digit',
  minute: '2-digit',
  timeZone: 'Africa/Lagos',
})

export const formatSoldAt = (iso: string) => dateTime.format(new Date(iso))

const escape = (s: string) =>
  s.replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' })[c]!)

/**
 * Prints a narrow till receipt in its own window, so the dashboard's A4 print
 * styles don't apply. Falls back to doing nothing if pop-ups are blocked.
 */
export function printReceipt(sale: Sale, facilityName: string, organizationName?: string) {
  const win = window.open('', '_blank', 'width=380,height=640')
  if (!win) return
  const rows = sale.items
    .map(
      (l) =>
        `<tr><td>${escape(l.product.name)}<br><small>${formatQty(l.quantity)} × ${formatNaira(l.unit_price)}${
          l.batch ? ` · ${escape(l.batch.batch_no)}` : ''
        }</small></td><td class="r">${formatNaira(l.line_total)}</td></tr>`,
    )
    .join('')
  const line = (label: string, value: string, strong = false) =>
    `<tr${strong ? ' class="total"' : ''}><td>${label}</td><td class="r">${value}</td></tr>`

  win.document
    .write(`<!doctype html><html><head><meta charset="utf-8"><title>${escape(sale.sale_no ?? 'Receipt')}</title>
<style>
  body { font: 13px/1.4 ui-monospace, Consolas, monospace; margin: 0; padding: 12px; color: #000; }
  h1 { font-size: 15px; margin: 0; text-align: center; } p { margin: 2px 0; text-align: center; }
  table { width: 100%; border-collapse: collapse; margin-top: 8px; } td { padding: 3px 0; vertical-align: top; }
  .r { text-align: right; white-space: nowrap; } small { color: #444; }
  .sep td { border-top: 1px dashed #000; } .total td { font-weight: 700; font-size: 15px; }
  .void { text-align: center; font-weight: 700; border: 2px solid #000; margin: 8px 0; padding: 4px; }
  @page { size: 80mm auto; margin: 4mm; }
</style></head><body>
<h1>${escape(facilityName)}</h1>
${organizationName ? `<p>${escape(organizationName)}</p>` : ''}
<p>${escape(sale.sale_no ?? '')} · ${formatSoldAt(sale.sold_at)}</p>
${sale.customer_name ? `<p>Customer: ${escape(sale.customer_name)}</p>` : ''}
${sale.status === 'voided' ? '<div class="void">VOIDED</div>' : ''}
<table>${rows}
<tr class="sep"><td></td><td></td></tr>
${line('Subtotal', formatNaira(sale.subtotal))}
${sale.discount > 0 ? line('Discount', `−${formatNaira(sale.discount)}`) : ''}
${line('Total', formatNaira(sale.total), true)}
${line(paymentLabel(sale.payment_method), sale.amount_tendered != null ? formatNaira(sale.amount_tendered) : formatNaira(sale.total))}
${sale.change_due > 0 ? line('Change', formatNaira(sale.change_due)) : ''}
</table>
${sale.payment_reference ? `<p>Ref: ${escape(sale.payment_reference)}</p>` : ''}
${sale.sold_by ? `<p>Served by ${escape(sale.sold_by.name)}</p>` : ''}
<p style="margin-top:10px">Thank you</p>
</body></html>`)
  win.document.close()
  win.focus()
  win.print()
}
