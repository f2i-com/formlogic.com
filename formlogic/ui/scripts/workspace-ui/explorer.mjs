// Local file only. No host, test account, or guest database required.
import { chromium, expect } from '@playwright/test'
import { readFile } from 'node:fs/promises'

const base = new URL('../../../../docs/connections/', import.meta.url)
const index = JSON.parse(await readFile(new URL('coverage.json', base), 'utf8'))
const ledger = JSON.parse(await readFile(new URL('ledger.json', base), 'utf8'))
const browser = await chromium.launch()
try {
  for (const width of [360, 1440]) {
    const page = await browser.newPage({ viewport: { width, height: 920 }, offline: true })
    const errors = []
    page.on('pageerror', e => errors.push(e.message))
    page.on('request', r => { if (!r.url().startsWith('file:')) errors.push(r.url()) })
    await page.goto(new URL('explorer.html#C161', base).href)
    const items = page.locator('.item')
    await expect(items).toHaveCount(450)
    await expect(page.locator('#details h2')).toHaveText('Review outbound stock movement')
    if (process.env.EXPLORER_CAPTURE) {
      await page.screenshot({ path: process.env.EXPLORER_CAPTURE + width + '.png' })
    }
    for (const [stage, count] of Object.entries(index.stages)) {
      await page.locator('[data-stage="'+stage+'"]').click()
      await expect(items).toHaveCount(count)
    }
    await page.getByRole('button', {name: 'Clear filters'}).click()
    for (const kind of ['native','review','lookup','return','unregistered']) {
      await page.locator('#runtime').selectOption(kind)
      await expect(items).toHaveCount(ledger.connections.filter(r=>(r.runtime||'unregistered')===kind).length)
    }
    await page.getByRole('button', {name: 'Clear filters'}).click()
    await page.locator('#wave').selectOption('4')
    await expect(items).toHaveCount(212)
    await page.locator('#policy').selectOption('private')
    await page.locator('#mode').selectOption('Restricted')
    await expect(items).toHaveCount(ledger.connections.filter(r => r.wave === 4 &&
      r.policies.includes('private') && r.mode === 'Restricted').length)
    await page.getByRole('button', {name: 'Clear filters'}).click()
    await page.locator('#search').fill('no matching connection here')
    await expect(items).toHaveCount(0)
    await page.locator('#search').fill('C154')
    await expect(items).toHaveCount(1)
    await items.first().press('Enter')
    await expect(page.locator('#details')).toContainText('Identify rebuild machine')
    await page.locator('summary').last().click()
    await expect(page.getByRole('link', {name: /Open review data/})).toBeVisible()
    expect(await page.evaluate(() => document.documentElement.scrollWidth)).toBeLessThanOrEqual(width)
    expect(errors).toEqual([])
    await page.close()
    console.log('Offline review passed at ' + width + 'px')
  }
} finally {
  await browser.close()
}
