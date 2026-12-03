---
title: "Link a Course Product to Forj"
audience: [end-user]
wp_admin_path: "Products → Edit product → Product data → General"
---

# Link a Course Product to Forj

Do this once for each WooCommerce product that sells a Forj course or course bundle. You need access to the product in WordPress and to the course in Forj.

## In WordPress

1. Go to **Products** and open the course product.
2. In **Product data**, open the **General** tab.
3. Tick **Forj Learn product**.
4. Click **Update**.
5. Under the checkbox, note the two values shown:
   - **External ID namespace** and **ID**, for example `woocommerce-product-id` and `1234`
   - **Product URL**

The checkbox appears on simple products and simple subscription products only.

## In Forj

Work in the Forj community connected to this website. Your organization may have more than one, for example a test community and a live one. A link made in one community does not carry over to another.

1. Open the course or course bundle.
2. In its commerce settings, add an external ID with the namespace and ID from WordPress.
3. Add the product URL, so buyers who start in Forj are sent to the WooCommerce product page.
4. Save.

You can add the same course to more than one product. For example, a live product and a recorded product can both grant the same course.

## Check it

Place a test order for the product. On the order screen, the line item shows **Forj Learn: fulfilled** within a few minutes. Reload the page to see updates.

- **failed**: the reason appears under the status. A missing link in Forj is the most common cause.
- **pending**: Forj has the purchase but cannot give access yet. Make sure the course is published, or that the bundle contains a published course.
- If Forj will not save the external ID and shows "is invalid", check that you are in the community connected to this website. If it still fails, contact Forj support.
