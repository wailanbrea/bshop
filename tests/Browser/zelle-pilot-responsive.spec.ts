import { test, expect } from './tablet.fixture';

test.use({ serviceWorkers: 'block' });

test('Zelle pilot shows setup, one-time authorization, diagnostics and revocation', async ({page, businessState}) => {
    let device: number | null = null;
    let received = false;
    await page.route('**/stores/1/zelle-pilot**', async route => {
        const method = route.request().method();
        if (method === 'POST') {
            device = 1;
            return route.fulfill({json: {token: 'a'.repeat(64)}});
        }
        if (method === 'DELETE') {
            device = null;
            return route.fulfill({status: 204});
        }
        const date = '2026-12-11T20:00:00Z';
        return route.fulfill({json: {
            device, pattern: 'A'.repeat(180), last_seen: received && device ? date : null,
            events: received ? [{id: 1, payer: 'PRUEBA KEYLA', amount: '1.00', received: date, duplicate: true}] : [],
        }});
    });
    await page.goto('/app/configuracion');
    const summary = page.getByText('Zelle · Prueba con iPhone', {exact: true});
    await summary.click();
    const panel = page.getByRole('region', {name: 'Prueba de Zelle'});
    await panel.getByText('Cómo configurar Atajos en el iPhone').click();
    await panel.getByText('Generar clave para el iPhone').click();
    await panel.getByText('Ver autorización').click();
    await expect(panel.getByText('a'.repeat(64), {exact: true})).toBeVisible();
    expect(await panel.evaluate(el => el.scrollWidth - el.clientWidth)).toBeLessThanOrEqual(1);
    expect(await page.evaluate(() => document.documentElement.scrollWidth - window.innerWidth)).toBeLessThanOrEqual(1);
    await summary.click();
    await expect(panel).toHaveCount(0);
    await summary.click();
    await expect(panel.getByText('Esperando al iPhone')).toBeVisible();
    await expect(panel.getByText('Ver autorización')).toHaveCount(0);
    received = true;
    await panel.getByText('Actualizar', {exact:true}).click();
    await expect(panel.getByText('Posible duplicado')).toBeVisible();
    await panel.getByText('Revocar clave').click();
    await panel.getByText('Confirmar revocación').click();
    await expect(panel.getByText('Sin clave activa')).toBeVisible();
    expect(businessState.writes).toBe(0);
});
