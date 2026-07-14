const puppeteer = require('puppeteer');

(async () => {
  const browser = await puppeteer.launch({
    headless: true, // running in headless mode
    args: ['--no-sandbox', '--disable-setuid-sandbox', '--window-size=1920,1080']
  });
  const page = await browser.newPage();
  
  await page.setViewport({ width: 1920, height: 1080 });

  await page.evaluateOnNewDocument(() => {
    // Make outer sizes match inner sizes so devtools-detector thinks it's a normal window
    Object.defineProperty(window, 'outerWidth', { get: () => window.innerWidth });
    Object.defineProperty(window, 'outerHeight', { get: () => window.innerHeight });
    
    // We can also prevent the location redirect by overriding location.href setter if we use a Proxy
    // But let's try the sizing fix first.
  });

  page.on('response', async (response) => {
    if (response.url().includes('init') || response.url().includes('obtener/qr')) {
        console.log("RESPONSE: " + response.url() + " status: " + response.status());
        try {
            const json = await response.text();
            console.log("BODY of " + response.url() + ":", json);
        } catch (e) {}
    }
  });

  try {
    console.log("Navigating...");
    await page.goto('https://siat.impuestos.gob.bo/rnc/public/datos-contribuyente/570c571d-70a4-11f1-86dd-1727e5d77a65', { waitUntil: 'networkidle0', timeout: 30000 });
    console.log("Navigation complete.");
  } catch (e) {
    console.log("Navigation error:", e);
  }
  
  await browser.close();
})();
