import { execFileSync } from "node:child_process";
import { expect } from "@playwright/test";
import { COMPOSE_FILE } from "./env.ts";

/** Rows of a query on the store database, through the e2e MySQL container. */
export function query(sql: string): string[][] {
  const output = execFileSync(
    "docker",
    ["compose", "-f", COMPOSE_FILE, "exec", "-T", "-e", "MYSQL_PWD=root", "mysql",
      "mysql", "-uroot", "-N", "-B", "sylius_monei_prod", "-e", sql],
    { encoding: "utf8", stdio: ["ignore", "pipe", "pipe"] },
  );
  return output.split("\n").filter(Boolean).map((line) => line.split("\t"));
}

/** The WHERE condition on `sylius_payment p` for the payment bound to a MONEI payment. */
function boundTo(moneiId: string): string {
  if (!/^[A-Za-z0-9]+$/.test(moneiId)) throw new Error(`not a MONEI payment id: ${moneiId}`);
  return `JSON_UNQUOTE(JSON_EXTRACT(p.details, '$.monei.id')) = '${moneiId}'`;
}

/** The Sylius payment bound to a MONEI payment, and the states of its notify (callback) requests. */
export function paymentByMoneiId(moneiId: string): { state: string; notifyRequests: string[] } | null {
  const rows = query(
    `SELECT p.state, COALESCE(GROUP_CONCAT(r.state ORDER BY r.created_at), '') FROM sylius_payment p ` +
      `LEFT JOIN sylius_payment_request r ON r.payment_id = p.id AND r.action = 'notify' ` +
      `WHERE ${boundTo(moneiId)} GROUP BY p.id`,
  );
  if (rows.length === 0) return null;
  const [state, notify] = rows[0];
  return { state, notifyRequests: notify ? notify.split(",") : [] };
}

/** Status (return page) requests of the Sylius payment bound to a MONEI payment. */
export function statusRequestCount(moneiId: string): number {
  const rows = query(
    `SELECT COUNT(*) FROM sylius_payment p ` +
      `JOIN sylius_payment_request r ON r.payment_id = p.id AND r.action = 'status' ` +
      `WHERE ${boundTo(moneiId)}`,
  );
  return Number(rows[0][0]);
}

type OrderState = {
  orderId: string;
  number: string;
  paymentId: string;
  state: string;
  paymentState: string;
  payment: string;
};

/** The order and the Sylius payment bound to a MONEI payment, with their states. */
export function orderByMoneiId(moneiId: string): OrderState | null {
  const rows = query(
    `SELECT o.id, o.number, p.id, o.state, o.payment_state, p.state FROM sylius_payment p ` +
      `JOIN sylius_order o ON o.id = p.order_id ` +
      `WHERE ${boundTo(moneiId)}`,
  );
  if (rows.length === 0) return null;
  const [orderId, number, paymentId, state, paymentState, payment] = rows[0];
  return { orderId, number, paymentId, state, paymentState, payment };
}

/** A test email, checked before it goes into SQL. */
function customerEmailCondition(email: string): string {
  if (!/^[A-Za-z0-9.@-]+$/.test(email)) throw new Error(`not a test email: ${email}`);
  return `c.email = '${email}'`;
}

function placedByEmailCondition(email: string): string {
  return `${customerEmailCondition(email)} AND o.state <> 'cart'`;
}

export function customerIdByEmail(email: string): string | null {
  return query(`SELECT c.id FROM sylius_customer c WHERE ${customerEmailCondition(email)}`)[0]?.[0] ?? null;
}

export function moneiCustomerByEmail(email: string): { moneiCustomerId: string; mode: string } | null {
  const row = query(
    `SELECT m.monei_customer_id, m.mode FROM monei_customer m ` +
      `JOIN sylius_customer c ON c.id = m.customer_id WHERE ${customerEmailCondition(email)}`,
  )[0];
  return row ? { moneiCustomerId: row[0], mode: row[1] } : null;
}

/**
 * The MONEI payment id of the newest Sylius payment of the order a guest placed, or null. The
 * inline flow leaves the pay page on its own, so the specs find the payment by the guest email.
 */
export function moneiIdByEmail(email: string): string | null {
  const rows = query(
    `SELECT JSON_UNQUOTE(JSON_EXTRACT(p.details, '$.monei.id')) FROM sylius_payment p ` +
      `JOIN sylius_order o ON o.id = p.order_id JOIN sylius_customer c ON c.id = o.customer_id ` +
      `WHERE ${placedByEmailCondition(email)} AND JSON_EXTRACT(p.details, '$.monei.id') IS NOT NULL ORDER BY p.id DESC LIMIT 1`,
  );
  return rows[0]?.[0] ?? null;
}

/** The MONEI payment id of the newest Sylius payment of an order, by the token in its order page URL, or null. */
export function moneiIdByOrderToken(token: string): string | null {
  if (!/^[A-Za-z0-9~_-]+$/.test(token)) throw new Error("not an order token");
  const rows = query(
    `SELECT JSON_UNQUOTE(JSON_EXTRACT(p.details, '$.monei.id')) FROM sylius_payment p ` +
      `JOIN sylius_order o ON o.id = p.order_id ` +
      `WHERE o.token_value = '${token}' AND JSON_EXTRACT(p.details, '$.monei.id') IS NOT NULL ORDER BY p.id DESC LIMIT 1`,
  );
  return rows[0]?.[0] ?? null;
}

/** The number of orders a guest placed. */
export function placedOrderCount(email: string): number {
  const rows = query(
    `SELECT COUNT(*) FROM sylius_order o JOIN sylius_customer c ON c.id = o.customer_id WHERE ${placedByEmailCondition(email)}`,
  );
  return Number(rows[0][0]);
}

/** Polls the state of the Sylius payment bound to a MONEI payment: the callback sets it a moment later. */
export const expectSyliusPayment = (moneiId: string, state: string) =>
  expect.poll(() => orderByMoneiId(moneiId)?.payment, { timeout: 90_000 }).toBe(state);

/** Amounts of the refund plugin's refunds of an order, by order number. */
export function recordedRefunds(orderNumber: string): number[] {
  if (!/^[A-Za-z0-9-]+$/.test(orderNumber)) throw new Error(`not an order number: ${orderNumber}`);
  return query(
    `SELECT r.amount FROM sylius_refund_refund r JOIN sylius_order o ON o.id = r.order_id ` +
      `WHERE o.number = '${orderNumber}' ORDER BY r.id`,
  ).map(([amount]) => Number(amount));
}
