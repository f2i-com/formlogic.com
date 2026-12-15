import { expect, test } from '@playwright/test';
import release from '../src/lib/botRelease.json' with { type: 'json' };

for (const mode of ['neural', 'classic', 'missing model', 'captions']) {
  test(`the opt-in guide uses local speech assets and fits small screens (${mode})`, async ({ page }) => {
    await page.setViewportSize({ width: 320, height: 690 });
    await page.emulateMedia({ reducedMotion: 'reduce' });
    const assets: URL[] = [];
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
      await expect(page.locator('.bc-guide-answer')).toContainText('workspace preview');
      await expect(page.getByRole('tablist', { name: 'Product tour' })).toBeInViewport();
      await controls.getByRole('button', { name: 'Next' }).click();
      await expect(page.locator('.bc-guide-answer')).toContainText('Field Ops');
      await expect(page.locator('html')).not.toHaveAttribute('data-guide-audio');
    } else {
      await expect(page.locator('html')).toHaveAttribute('data-guide-audio', '24000');
    }
    const expected = ['bot-embed.js'];
    if (webAudio && mode !== 'captions') expected.push('tts.wasm');
    if (webAudio && (mode === 'neural' || mode === 'missing model')) expected.push('neural.ttsn');
    expect(assets.map(url => url.href)).toEqual(
      expected.map(name => new URL(`/bot/${name}?v=${release.tag}`, page.url()).href),
    );
    await controls.getByRole('button', { name: 'Finish' }).click();
    await expect(controls).toBeHidden();
    const hide = page.getByRole('button', { name: 'Hide interactive guide', exact: true });
    await expect(hide).toBeInViewport({ ratio: 1 });
    await hide.click();
    await expect(hide).toBeHidden();
  });
}
