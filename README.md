# DHL for WooCommerce eCS Asia (Cybdyn Systems Fork)

[![Version](https://img.shields.io/badge/version-2.0.0-blue.svg)](https://github.com/Cybdyn-Systems/dhl-for-woocommerece-ecs)
[![License](https://img.shields.io/badge/license-GPLv3-green.svg)](https://www.gnu.org/licenses/gpl-3.0.html)
[![WordPress](https://img.shields.io/badge/WordPress-4.6%2B-blue.svg)](https://wordpress.org/)
[![WooCommerce](https://img.shields.io/badge/WooCommerce-3.0%2B-purple.svg)](https://woocommerce.com/)

This *new* unofficial plugin for WooCommerce allows easy label creation for DHL eCommerce Asia.

This codebase has had a security audit and has been checked for vulnerabilities as of **V2.0.0** using Fable 5.2.
**DO NOT** use the original codebase by DHL & Shadim. It has 6 moderate security issues which puts your customer data and site at risk.

## 📋 Plugin Information

- **Original Authors:** DHL & Shadim
- **New Author**: Cybdyn Systems
- **Tested up to PHP:** 8.5
- **Tested up to WordPress:** 7.0
- **Tested up to WooCommerce:** 10.0.7
- **License:** GPLV3
- **License URL:** [https://www.gnu.org/licenses/gpl-3.0.html]()

## 📖 Description

The plugin is compatible with the following DHL service offerings depending on your origin country:

- **DHL eCommerce Asia:** AU, CN, HK, IN, JP, KR, MY, NZ, PH, SG, TH, TW, VN

## ✨ Features

- **Fast and Easy Label Creation** - Generate shipping labels for your national and international orders with ease.
- **Automatic Tracking Codes** - Automatically receive a tracking code for each label created.
- **Additional Delivery Services** - Access additional services such as shipment insurance.
- **Return Parcel Handling** - Print return labels with a return address, making it easy for customers to return shipments.

## 🚀 Installation & Configuration

You must have a Client Id, Client Secret, Pickup Account ID, Soldto Account ID and Customer Prefix from DHL. If you do not have them, contact DHL

1. [Download](https://github.com/Cybdyn-Systems/dhl-for-woocommerece-ecs/releases) the latest ZIP file from the GitHub repository.
2. In WordPress Admin, navigate to **Plugins → Add New** and click **Upload Plugin**.
   *NOTE: If you have the old version from DHL & Shadim installed (non-fork), be sure to delete it first before switching to this Cybdyn Systems (fork) version.*
3. Upload the ZIP file directly and click **Install Now**.
4. Activate the plugin through the **Plugins** screen.
5. Navigate to **WooCommerce → Settings → Shipping** to configure the DHL settings.

## 📞 Support

For more detailed instructions on how to set up your store and configure the plugin, please visit:

- **Site Overview:** [DHL WooCommerce](https://www.dhl.com/au-en/microsites/supply-chain/fulfillment-network/how-it-works/getting-started/fulfillment-for-woo-commerce.html)
- **FAQs:** [DHL FAQ](https://www.dhl.com/au-en/home/ecommerce/business-help-center/dhl-ecommerce-faq-for-business-shipping.html)
- **Integration Options:** [DHL Integration](https://www.dhl.com/au-en/home/dhl-for-your-business/why-partner-with-us/integrations-and-tools.html)

## 📝 Changelog

### Version 2.0.0

**Added:**

- Print Label prints PDF and PNG labels directly from the shipment panel. ZPL labels can only be downloaded.
- Show Tracking lists DHL's delivery events in the order.
- Reprint from DHL to get an existing label again.
- Edit Label changes a label and keeps its shipment ID (it isn't available after closeout).
- DHL Request Pickup will book a collection for shops in AU, CN, IN, MY, TH and VN. Shops in China can also download a pickup label.
- DHL Send Manifest for shops DHL has certified to print their own labels (it is off by default).
- DHL Pickup page in the WooCommerce menu, where you can also book a pickup without selecting orders.
- A warning will show in the admin if your DHL label folder can be opened from the internet (since IIS and Nginx ignore `.htaccess`).
- Developer hooks: `pr_shipping_dhl_show_tracking`, `pr_shipping_dhl_label_edited`, `pr_shipping_dhl_manifest_sent` and `pr_shipping_dhl_manifest_shipment_id`.

**Products & Countries:**

- New products. Document Domestic, Parcel Bulky Service Domestic and Parcel Return.
- Shops in JP, KR, NZ, PH and TW are now supported.
- More origin countries for some existing international products.
- Manufacturer address fields on products, sent only with US shipments.
- PAN tax ID, CSB-V and e-waybill details as well as a downloadable export invoice in India.
- The HS code is now required for exports in India.
- Each battery product in an international order is now declared to DHL separately.

**Fixed:**

- The "Delete Label" link is now a button.
- Maximum weight, postcode format and a limit of 10 different products per international order.
- Blank recipient name or address, and addresses too long for DHL.
- Shipment ID prefix, which is also checked when you save the settings.
- Country of origin now uses the product's "Country of Manufacture" instead of always using the shop's country.
- Weights in lbs and oz are converted correctly.
- Long Thai and Chinese text no longer breaks the request.
- Battery products are no longer declared as "no lithium" in mixed orders.
- Order value ignores virtual items and is correct for free orders.
- Phone numbers can have 20 characters, long fields are fitted to DHL's limits, and `|` is removed.
- The shop's company name is now sent with its address.
- Two Vietnam province names match DHL's list, and Vietnam domestic values are rounded to the nearest 500 dong.
- Bulk label creation no longer adds Open Box to international orders.
- A partly refused closeout shows which orders failed and why. Only accepted orders are marked as handed over.
- A closeout is recorded even if its PDF can't be saved.
- A label stays on the order until DHL confirms the deletion. If DHL refuses, you can still remove it.
- A retry after a lost answer first asks DHL to delete the earlier shipment, to avoid duplicates.
- DHL's "success with warning" answer counts as success.
- Saving an order no longer empties its label details.
- Logins work with `&`, `#` and `+`, and the saved login is cleared when the account or sandbox setting changes.
- Browsers load the new scripts and styles after an update.
- Creating labels in bulk no longer crashes on PHP 8 when the PDF's are merged.
- The Additional Weight setting now works with a decimal comma (0,5).
- An order can't get a second label from another tab or an outdated page.
- Cash on delivery now follows the choice saved on the order, also when labels are created in bulk.
- A new label no longer shows as handed over when the order's old label was closed out.
- The order page shows an error if creating or deleting a label times out, instead of staying locked.
- The Test Connection button shows an error if the server fails, instead of staying on "Testing Connection...".
- The Customer Prefix from DHL is now required. Labels can't be created while it is empty.
- `&` in the shop's contact name or address is no longer sent to DHL as `&amp;`.
- Clearer errors. A failed login no longer gives a blank message, and DHL's own reason is shown when there is one.
- Cash on delivery is only sent to DHL for domestic orders, also when labels are created in bulk.

**Security:**

- Login details, customer data and label files are masked in the debug log.
- Debug logging is now disabled by default.
- Only shop staff can download closeout files.
- Bulk actions check the user's permissions and that the request is genuine.
- Tracking shortcodes only show tracking to shop staff, the order's customer, and guests with the order key or on the order tracking page.
- Creating and deleting a label now checks that the user may edit that order.
- Downloading, merging or deleting a label can only touch DHL label files in the label folder.
- DHL's error messages, tracking details and product details are escaped before they are shown.

**Removed:**

1. Unused scripts, styles and images (Deutsche Post, Packstation, Fancybox and jQuery UI tooltip).
2. The unused duplicate `class-pr-dhl-wc-order.php` in the main folder.
3. The unused `includes/class-pr-dhl-wc-notice.php` and its script.
4. The FPDF tutorial files.

### Version 1.1.3

**Fixed:**

- Updated the API for USA shipments to handle their new tariff structure.
- PHPStorm reformatted the entire codebase using the included ".editorconfig" file.
- "README.md" overhauled.
- Fixed a bug that prevented Canadian shipments from being created.
- Outdated URL's updated.

### Version 1.1.2

**Fixed:**

- Style improvements.
- Settings page improvements.
- Grammar improvements.

### Version 1.1.1

**Fixed:**

- Authorization error resolution.

### Version 1.1.0

**Added:**

- Send the company name to the REST API.

**Fixed:**

- JSON decode fatal error.

### Version 1.0.0

- Initial public release.

## 📜 Licenses

**Barcode** support (C) 2013 David S. Tufts (MIT License).
**PDFMerger** by Jarrod Nettles December 2009 (Open Source).
