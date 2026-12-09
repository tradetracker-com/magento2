/*
 * Copyright Magmodules.eu. All rights reserved.
 * See COPYING.txt for license details.
 */

import { test, expect } from '@playwright/test';
import ConfigPage from 'Pages/backend/ConfigPage';

const LOG_ENDPOINT = /\/tradetracker\/log\/stream\//;
const MARKUP = '<img src="x" onerror="window.tradetrackerMarkupRan = true"><b>bold</b>';

/**
 * The Debug Log and Error Log buttons show the last log lines in a modal. A log line is text: it
 * carries exception messages and answers of the TradeTracker API, so markup inside a line must be
 * shown as it was written and never become part of the page.
 */
test.describe('log viewer on the configuration page', () => {
  for (const type of ['debug', 'error']) {
    test(`a ${type} log line with markup is shown as text`, async ({ page }) => {
      await page.route(LOG_ENDPOINT, (route) => route.fulfill({
        contentType: 'application/json',
        body: JSON.stringify({ result: [{ date: `2026-01-01 ${MARKUP}`, msg: `message ${MARKUP}` }] }),
      }));

      const config = new ConfigPage(page);
      await config.open('tradetracker_general');
      await config.expandAllGroups();

      const [response] = await Promise.all([
        page.waitForResponse((r) => LOG_ENDPOINT.test(r.url())),
        page.locator(`#tradetracker-button_${type}`).click(),
      ]);
      expect(response.status()).toBe(200);

      const item = page.locator(`#tradetracker-result_${type} .tradetracker-result_${type}-item`);
      await expect(item).toHaveCount(1);
      await expect(item.locator('strong')).toHaveText(`2026-01-01 ${MARKUP}`);
      await expect(item.locator('p')).toHaveText(`message ${MARKUP}`);
      await expect(item.locator('img, b'), 'no element came out of the log line').toHaveCount(0);
      expect(await page.evaluate(() => (window as { tradetrackerMarkupRan?: boolean }).tradetrackerMarkupRan)).toBeUndefined();
    });
  }
});
