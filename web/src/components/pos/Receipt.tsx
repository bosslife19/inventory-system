import { Printer } from 'lucide-react'
import { formatNaira, formatQty } from '../../lib/format'
import { paymentLabel } from '../../lib/pos-queries'
import { formatSoldAt } from '../../lib/receipt'
import type { Sale } from '../../lib/types'

/** A sale as the receipt shows it, on screen. */
export function ReceiptView({ sale, onPrint }: { sale: Sale; onPrint?: () => void }) {
  return (
    <div className="receipt">
      <div className="receipt-head">
        <div>
          <strong className="mono">{sale.sale_no}</strong>
          <div className="muted small">
            {formatSoldAt(sale.sold_at)}
            {sale.sold_by ? ` · ${sale.sold_by.name}` : ''}
            {sale.customer_name ? ` · ${sale.customer_name}` : ''}
          </div>
        </div>
        {sale.status === 'voided' ? (
          <span className="badge badge-critical" title={sale.void_reason ?? undefined}>
            Voided
          </span>
        ) : (
          <span className="badge badge-ok">Paid · {paymentLabel(sale.payment_method)}</span>
        )}
      </div>
      <table className="receipt-lines">
        <tbody>
          {sale.items.map((l) => (
            <tr key={l.id}>
              <td>
                {l.product.name}
                <div className="muted small">
                  {formatQty(l.quantity)} × {formatNaira(l.unit_price)}
                  {l.batch ? ` · batch ${l.batch.batch_no}` : ''}
                </div>
              </td>
              <td className="num">{formatNaira(l.line_total)}</td>
            </tr>
          ))}
        </tbody>
        <tfoot>
          <tr>
            <td>Subtotal</td>
            <td className="num">{formatNaira(sale.subtotal)}</td>
          </tr>
          {sale.discount > 0 && (
            <tr>
              <td>Discount</td>
              <td className="num">−{formatNaira(sale.discount)}</td>
            </tr>
          )}
          <tr className="receipt-total">
            <td>Total</td>
            <td className="num">{formatNaira(sale.total)}</td>
          </tr>
          {sale.amount_tendered != null && (
            <tr>
              <td>Cash received</td>
              <td className="num">{formatNaira(sale.amount_tendered)}</td>
            </tr>
          )}
          {sale.change_due > 0 && (
            <tr>
              <td>Change</td>
              <td className="num">{formatNaira(sale.change_due)}</td>
            </tr>
          )}
        </tfoot>
      </table>
      {sale.payment_reference && <p className="muted small">Reference: {sale.payment_reference}</p>}
      {sale.status === 'voided' && (
        <p className="muted small">
          Voided{sale.voided_by ? ` by ${sale.voided_by.name}` : ''}: {sale.void_reason}. The stock was put back on the
          Stock Card.
        </p>
      )}
      {onPrint && (
        <button type="button" className="btn btn-ghost btn-sm" onClick={onPrint}>
          <Printer size={15} /> Print receipt
        </button>
      )}
    </div>
  )
}
