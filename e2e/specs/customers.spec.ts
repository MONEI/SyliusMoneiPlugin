import { expect, test } from "@playwright/test";
import { adminPage, deleteShopUser } from "../utils/admin.ts";
import {
  PRODUCTS,
  VISA_CHALLENGE,
  addToCart,
  answerThreeDsChallenge,
  checkoutToSummary,
  expectThankYou,
  payCardOnHostedPage,
  placeHostedOrder,
  registerBuyer,
  uniqueEmail,
} from "../utils/checkout.ts";
import { methodName, storeUrl } from "../utils/env.ts";
import { deleteCustomer, getCustomer, getPayment } from "../utils/monei.ts";
import { customerIdByEmail, moneiCustomerByEmail } from "../utils/sylius.ts";

test.use({ trace: "off", screenshot: "off", video: "off" });

test("hosted card links a registered buyer, skips guests, and admin deletion erases the link", async ({ page, browser }) => {
  const buyerEmail = await registerBuyer(page);
  const method = methodName("monei_card_hosted");
  await addToCart(page, PRODUCTS.sticker);
  await checkoutToSummary(page, method);
  const paymentId = await placeHostedOrder(page);

  const customerId = customerIdByEmail(buyerEmail);
  const mapping = moneiCustomerByEmail(buyerEmail);
  if (!customerId || !mapping) throw new Error("registered buyer has no customer mapping");
  try {
    expect(mapping.mode).toBe("test");
    expect((await getPayment(paymentId)).customerId).toBe(mapping.moneiCustomerId);
    const remote = await getCustomer(mapping.moneiCustomerId);
    expect(remote.status).toBe(200);
    expect(remote.platformCustomerId).toBe(customerId);

    await payCardOnHostedPage(page, VISA_CHALLENGE);
    await answerThreeDsChallenge(page, "complete");
    await expectThankYou(page);

    const guestContext = await browser.newContext({ baseURL: storeUrl() });
    try {
      const guest = await guestContext.newPage();
      const guestEmail = uniqueEmail("guest-customer");
      await addToCart(guest, PRODUCTS.sticker);
      await checkoutToSummary(guest, method, guestEmail);
      const guestPaymentId = await placeHostedOrder(guest);

      expect((await getPayment(guestPaymentId)).customerId).toBeUndefined();
      expect(moneiCustomerByEmail(guestEmail)?.moneiCustomerId).toBeUndefined();
    } finally {
      await guestContext.close();
    }

    const admin = await adminPage(browser);
    try {
      await deleteShopUser(admin, customerId);
      await expect.poll(() => moneiCustomerByEmail(buyerEmail)?.moneiCustomerId).toBeUndefined();
      await expect.poll(async () => (await getCustomer(mapping.moneiCustomerId)).status).toBe(404);
    } finally {
      await admin.context().close();
    }
  } finally {
    // A failure before the admin delete would leave the buyer on the shared MONEI test account.
    await deleteCustomer(mapping.moneiCustomerId);
  }
});
