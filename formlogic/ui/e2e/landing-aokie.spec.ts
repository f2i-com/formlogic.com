import { expect, test } from '@playwright/test';

test.use({ serviceWorkers: 'block' });

const recording = /\/aokie-demo[^/?#]*\.mp3(?:[?#].*)?$/i;
const cues = [
  'Keep your phone and your number. Pair your phone with Aokie over Bluetooth.',
  'When a customer calls, the receptionist in OAIY can pick up for you.',
  'Hi, could I book a haircut for Friday morning?',
  'I can send a request for Friday at ten. Does that work for you?',
  'The caller says yes. Aokie sends the call details to FormLogic.',
  'Open your SoftN app to review the request, check the transcript, and follow up.',
];

for (const viewport of [{ width: 1440, height: 900 }, { width: 390, height: 844 }]) {
  test(`Aokie loads on demand and plays the captioned recording at ${viewport.width}px`, async ({ page }) => {
    await page.setViewportSize(viewport);
    const requests: string[] = [];
    page.on('request', request => {
      // Vite development builds may load a small JS module exporting the asset URL.
      if (recording.test(request.url()) && request.resourceType() !== 'script') requests.push(request.url());
    });
    await page.goto('/');
    const player = page.getByRole('region', { name: 'Aokie audio demo' });
    const button = (name: string) => player.getByRole('button', { name, exact: true });
    const play = button('Play Aokie demo');
    const pause = button('Pause Aokie demo');
    const resume = button('Resume Aokie demo');
    const transcript = button('Read transcript');
    await expect(play).toBeVisible();
    await transcript.press('Enter');
    const dialog = page.getByRole('dialog', { name: 'Aokie demo transcript' });
    await expect(dialog).toBeVisible();
    for (const cue of cues) await expect(dialog).toContainText(cue);
    await page.keyboard.press('Escape');
    await expect(dialog).toBeHidden();
    await expect(transcript).toBeFocused();
    expect(requests).toEqual([]);

    await play.click();
    const audio = player.locator('audio');
    const currentTime = () => audio.evaluate((el: HTMLAudioElement) => el.currentTime);
    const position = player.getByRole('slider', { name: 'Demo position' });
    await expect(pause).toBeVisible();
    await expect.poll(currentTime).toBeGreaterThan(0);
    expect(requests.length).toBeGreaterThan(0);
    await expect(position).toHaveAttribute('min', '0');
    await expect(position).toHaveAttribute('max', '26.164');
    await button('Mute audio').click();
    await expect(audio).toHaveJSProperty('muted', true);
    await button('Unmute audio').click();
    await expect(audio).toHaveJSProperty('muted', false);
    await pause.click();
    await expect(audio).toHaveJSProperty('paused', true);
    await position.fill('10');
    await expect.poll(currentTime).toBeCloseTo(10, 1);
    await expect(player.getByText(cues[2]).filter({ visible: true })).toBeVisible();
    expect(await page.evaluate(() => document.documentElement.scrollWidth)).toBeLessThanOrEqual(viewport.width + 1);
    await resume.click();
    await expect.poll(currentTime).toBeGreaterThan(10);
    await expect(player.getByText(cues[3]).filter({ visible: true })).toBeVisible();
    await pause.click();
    await position.fill('25.5');
    await expect(player.getByText('For review')).toBeVisible();
    await expect(player.getByText('Friday at 10:00 am')).toBeVisible();
    await resume.click();
    await button('Replay Aokie demo').click();
    await expect(audio).toHaveJSProperty('paused', false);
    await expect.poll(currentTime).toBeLessThan(4.359);
    await expect(player.getByText(cues[0]).filter({ visible: true })).toBeVisible();
    await pause.click();
  });

  test(`Aokie keeps captions running when the recording is unavailable at ${viewport.width}px`, async ({ page }) => {
    await page.setViewportSize(viewport);
    let blocked = 0;
    await page.route(recording, route => {
      if (route.request().resourceType() === 'script') return route.continue();
      blocked++;
      return route.abort();
    });
    await page.goto('/');
    const player = page.getByRole('region', { name: 'Aokie audio demo' });
    const position = player.getByRole('slider', { name: 'Demo position' });
    await player.getByRole('button', { name: 'Play Aokie demo' }).click();
    await expect(player.getByText(/Audio unavailable/)).toBeVisible();
    expect(blocked).toBeGreaterThan(0);
    // Cross a speaker change on the silent clock, without simulating media events.
    await position.fill('10');
    await expect(player.getByText(cues[2]).filter({ visible: true })).toBeVisible();
    await expect(player.getByText(cues[3]).filter({ visible: true })).toBeVisible();
    await player.getByRole('button', { name: 'Pause Aokie demo' }).click();
    expect(Number(await position.inputValue())).toBeGreaterThanOrEqual(12.2);
  });
}

test('the illustrated call and seek control fit small screens even after a request arrives', async ({ page }) => {
  await page.goto('/');
  const demo = page.getByRole('region', { name: 'Aokie audio demo' });
  const slider = demo.getByRole('slider', { name: 'Demo position' });
  for (const width of [320, 360, 390, 768, 900]) {
    await page.setViewportSize({ width, height: 850 });
    for (const value of ['0', '13', '23']) {
      await slider.fill(value);
      const bounds = await slider.boundingBox();
      expect(bounds!.width).toBeGreaterThanOrEqual(44);
      const label = value === '0' ? 'Haircut request' : value === '13' ? 'Proposed time' : 'For review';
      const box = await demo.getByText(label, { exact: true }).boundingBox();
      expect(box!.x).toBeGreaterThanOrEqual(0);
      expect(box!.x + box!.width).toBeLessThanOrEqual(width);
    }
  }
});
