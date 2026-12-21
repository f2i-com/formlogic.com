import { expect, test } from '@playwright/test';
import release from '../src/lib/botRelease.json' with { type: 'json' };

for (const mode of ['neural', 'classic', 'missing model', 'captions']) {
  test(`the opt-in guide uses local speech assets and fits small screens (${mode})`, async ({ page }) => {
    await page.setViewportSize({ width: 320, height: 690 });
    await page.emulateMedia({ reducedMotion: 'reduce' });
    const assets: URL[] = [];
    const fallbacks: string[] = [];
    page.on('console', event => {
      if (event.text().includes('Neural voice unavailable')) fallbacks.push(event.text());
    });
    page.on('request', request => {
      const url = new URL(request.url());
      if (url.pathname.startsWith('/bot/')) assets.push(url);
    });
    if (mode === 'missing model') {
      await page.route('**/bot/neural.ttsn*', route => route.fulfill({ status: 404, body: '' }));
    }
    const webAudio = await page.evaluate(() => 'AudioBufferSourceNode' in window);
    test.skip(!webAudio && (mode === 'classic' || mode === 'missing model'), 'Requires Web Audio for synthesis');
    await page.addInitScript((mode) => {
      // Older saved preferences have no voiceEngine. They should get Neural automatically.
      const state = {
        renderMode: '2d',
        speechEnabled: mode !== 'captions',
        voiceEngine: mode === 'classic' ? 'classic' : undefined,
      };
      localStorage.setItem('formlogic-bot-guide-storage', JSON.stringify({ state, version: 4 }));
      // Exercise synthesis in the real WASM engine, without relying on a speaker.
      if (!('AudioBufferSourceNode' in window)) return;
      const start = AudioBufferSourceNode.prototype.start;
      AudioBufferSourceNode.prototype.start = function (...args) {
        const audio = this.buffer;
        if (audio && audio.getChannelData(0).some(sample => sample !== 0)) {
          document.documentElement.dataset.guideAudio = String(audio.sampleRate);
        }
        return start.apply(this, args);
      };
    }, mode);

    await page.goto('/');
    const tour = page.getByRole('button', { name: 'Take a guided tour' });
    await expect(tour).toBeVisible();
    expect(assets).toHaveLength(0);
    await tour.click();
    const controls = page.getByRole('group', { name: 'Tour navigation' });
    await expect(controls).toBeInViewport({ ratio: 1 });
    await expect(page.locator('.bc-guide-answer')).toContainText('Welcome to FormLogic');
    if (mode === 'captions' || !webAudio) {
      await controls.getByRole('button', { name: 'Next' }).click();
      await expect(page.locator('.bc-guide-answer')).toContainText('Salon Studio');
      await expect(page.getByRole('button', { name: 'Play Aokie demo', exact: true })).toBeInViewport();
      await controls.getByRole('button', { name: 'Next' }).click();
      await expect(page.locator('.bc-guide-answer')).toContainText('workspace preview');
      await expect(page.getByRole('tablist', { name: 'Product tour' })).toBeInViewport();
      await controls.getByRole('button', { name: 'Next' }).click();
      await expect(page.locator('.bc-guide-answer')).toContainText('Rooms, Equipment or Food');
      await controls.getByRole('button', { name: 'Next' }).click();
      await expect(page.locator('.bc-guide-answer')).toContainText('Field Ops');
      await expect(page.locator('html')).not.toHaveAttribute('data-guide-audio');
    } else {
      await expect(page.locator('html')).toHaveAttribute('data-guide-audio', '24000');
    }
    expect(fallbacks).toHaveLength(mode === 'missing model' && webAudio ? 1 : 0);
    expect(await page.evaluate(() => window.BotComputer?.version)).toBe(release.tag.slice(1));
    const expected = ['bot-embed.js'];
    if (webAudio && mode !== 'captions') expected.push('tts.wasm');
    if (webAudio && (mode === 'neural' || mode === 'missing model')) expected.push('neural.ttsn');
    expect(assets.map(url => url.href)).toEqual(
      expected.map(name => new URL(`/bot/${name}?v=${name === 'bot-embed.js' ? release.tag : release.ttsTag}`, page.url()).href),
    );
    await controls.getByRole('button', { name: 'Finish' }).click();
    await expect(controls).toBeHidden();
    const hide = page.getByRole('button', { name: 'Hide interactive guide', exact: true });
    await expect(hide).toBeInViewport({ ratio: 1 });
    await hide.click();
    await expect(hide).toBeHidden();
  });
}

test('a returning visitor keeps preferences without starting the guide or downloading speech', async ({ page }) => {
  const assets: string[] = [];
  page.context().on('request', request => {
    const { pathname } = new URL(request.url());
    if (/^\/bot\/|\/(BotComputerGuide|formlogicAiml|formlogicTour)-/.test(pathname)) assets.push(pathname);
  });
  await page.addInitScript(() => {
    const key = 'formlogic-bot-guide-storage';
    if (!localStorage.getItem(key)) {
      localStorage.setItem(key, JSON.stringify({
        version: 4, state: { enabled: true, voiceEngine: 'classic', preset: 'chloe', renderMode: '2d' },
      }));
    }
  });
  await page.goto('/');
  const show = page.getByRole('button', { name: 'Show interactive guide (bot.computer)' });
  await expect(show).toBeVisible();
  expect(assets).toEqual([]);
  await show.click();
  await expect(page.getByRole('button', { name: 'Hide interactive guide', exact: true })).toBeVisible();
  expect(assets.filter(path => path.startsWith('/bot/'))).toEqual(['/bot/bot-embed.js']);
  assets.length = 0;
  await page.reload();
  await expect(show).toBeVisible();
  expect(assets).toEqual([]);
  const saved = await page.evaluate(() => JSON.parse(localStorage.getItem('formlogic-bot-guide-storage')!).state);
  expect(saved).toMatchObject({ voiceEngine: 'classic', preset: 'chloe' });
  expect(saved).not.toHaveProperty('enabled');
});

test('the narrated tour and Salon Studio call do not speak over one another', async ({ page }) => {
  await page.emulateMedia({ reducedMotion: 'reduce' });
  await page.addInitScript(() => {
    const start = AudioBufferSourceNode.prototype.start;
    AudioBufferSourceNode.prototype.start = function (...args) {
      if (this.buffer?.getChannelData(0).some(value => value !== 0)) {
        const state = document.documentElement.dataset;
        state.line = String(Number(state.line ?? 0) + 1);
        const line = state.line;
        this.addEventListener('ended', () => { state.endedLine = line; }, { once: true });
      }
      return start.apply(this, args);
    };
  });
  await page.goto('/');
  await page.getByRole('button', { name: 'Take a guided tour' }).click();
  const next = page.getByRole('group', { name: 'Tour navigation' }).getByRole('button', { name: 'Next' });
  const html = page.locator('html');
  await expect(html).toHaveAttribute('data-line', '1');
  await next.click();
  await expect(page.locator('.bc-guide-answer')).toContainText('Salon Studio');
  await expect(html).toHaveAttribute('data-line', '2');
  await page.getByRole('button', { name: 'Play Aokie demo', exact: true }).click();
  const audio = page.getByRole('region', { name: 'Aokie audio demo' }).locator('audio');
  await expect.poll(() => audio.evaluate(element => element.currentTime)).toBeGreaterThan(0);
  await expect(html).toHaveAttribute('data-ended-line', '2', { timeout: 2000 });
  await next.click();
  await expect(html).toHaveAttribute('data-line', '3');
  await expect(audio).toHaveJSProperty('paused', true);
  await expect(page.getByRole('button', { name: 'Resume Aokie demo' })).toBeVisible();
});
