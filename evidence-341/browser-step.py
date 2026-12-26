# SPDX-FileCopyrightText: 2026 APS Conecta
# SPDX-License-Identifier: AGPL-3.0-or-later
"""The browser steps of APS-Conecta/farmacia#341, on the throwaway instance (make instance-up, `npm run build` first).

Usage: browser-step.py <folder for the pictures>. It prints one line per failure and ends 1 when there is one.
"""

import sys
import time
from pathlib import Path

from playwright.sync_api import TimeoutError as PlaywrightTimeout
from playwright.sync_api import expect, sync_playwright

BASE = "http://localhost:8090"
APP = f"{BASE}/index.php/apps/farmacia/"
SCRIPTS = "**/farmacia/js/**"
FAILURE = "«Farmacia» no se pudo cargar. Recarga la página y, si sigue igual, avisa al administrador."
FAILURE_S = 20
SHOTS = Path(sys.argv[1])
RUN = str(int(time.time()))
ROW = f"Ficticio de planilla {RUN}"
PLANILLA = f"Código;Producto;Categoría\nP-{RUN};{ROW};Salud mental (incluye tto OH)\n"
PRODUCT = f"Ficticio {RUN}"

failures = []


def check(what, passed):
    print(("ok    " if passed else "FAIL  ") + what)
    if not passed:
        failures.append(what)


def startup_screen(page, width):
    """With the app's script blocked, the spinner shows at once and the line only after 20 s; with it, neither stays."""
    screen = page.locator("#farmacia > .aps-startup")
    line = screen.get_by_role("alert")
    page.route(SCRIPTS, lambda route: route.abort())
    opened = time.monotonic()
    page.goto(APP, wait_until="domcontentloaded")
    try:
        screen.get_by_role("status").wait_for(timeout=5_000)
    except PlaywrightTimeout:
        check(f"{width}: the spinner shows at once", False)
        page.screenshot(path=str(SHOTS / f"startup-{width}.png"))
        page.unroute(SCRIPTS)
        return
    check(f"{width}: the spinner shows at once", True)
    check(f"{width}: the line is hidden at first", not line.is_visible())
    check(f"{width}: the line names the app", line.text_content().strip() == FAILURE)
    ring = screen.get_by_role("status").bounding_box()
    middle = ring["x"] + ring["width"] / 2
    area = page.locator("#farmacia").bounding_box()
    off = (middle - area["x"] - area["width"] / 2, ring["y"] + ring["height"] / 2 - area["y"] - area["height"] / 2)
    check(f"{width}: the spinner is in the middle of the app area, off by {off}", max(map(abs, off)) <= 1)
    page.screenshot(path=str(SHOTS / f"startup-{width}.png"))
    try:
        line.wait_for(state="visible", timeout=(FAILURE_S + 10) * 1000)
        after = time.monotonic() - opened
        check(f"{width}: the line shows after {after:.1f} s", after >= FAILURE_S)
    except PlaywrightTimeout:
        check(f"{width}: the line shows after 20 s", False)
    page.screenshot(path=str(SHOTS / f"startup-line-{width}.png"))
    page.unroute(SCRIPTS)
    page.goto(APP, wait_until="domcontentloaded")
    page.locator(".medication-list").first.wait_for(timeout=60_000)
    check(f"{width}: the app replaces the startup screen", screen.count() == 0 and page.get_by_text(FAILURE).count() == 0)


def busy(page, label, picture):
    """The form's button while its write is held: disabled, its label kept, a 20 px spinner before it."""
    button = page.locator("form.medication-detail button[type=submit]")
    try:
        expect(button).to_be_disabled()
        expect(button.locator(".button-vue__text")).to_have_text(label)
        expect(button.locator(".button-vue__icon [aria-label='Cargando…'] svg[width='20'][height='20']")).to_be_visible()
        icon, text = (button.locator(f".button-vue__{part}").bounding_box() for part in ("icon", "text"))
        check(f"{picture}: «{label}» is busy, its spinner left of its label", icon["x"] + icon["width"] <= text["x"] + 1)
        check(f"{picture}: no «Guardando…»", "Guardando" not in page.locator("#content-vue, #farmacia").first.inner_text())
    except AssertionError as error:
        check(f"{picture}: «{label}» is busy ({str(error).splitlines()[0]})", False)
    page.screenshot(path=str(SHOTS / f"{picture}.png"))


LAYOUT = """() => {
	const out = []
	if (document.documentElement.scrollWidth > innerWidth) out.push('sideways scroll')
	const root = document.querySelector('#content-vue')
	const buttons = [...root.querySelectorAll('button')].filter((b) => b.checkVisibility({ visibilityProperty: true, opacityProperty: true }))
		// The menu that a narrow window keeps closed, off screen.
		.filter((b) => !b.closest('.app-navigation--closed, [inert], [aria-hidden="true"]'))
	if (buttons.length === 0) out.push('no button found')
	const panel = root.querySelector('.app-sidebar')
	for (const b of buttons) {
		b.scrollIntoView({ block: 'center', inline: 'nearest' })
		const r = b.getBoundingClientRect()
		if (r.width === 0) continue
		const name = b.innerText.trim() || b.ariaLabel
		if (r.left < -1 || r.right > innerWidth + 1) { out.push(`unreachable: ${name}`); continue }
		const hit = document.elementFromPoint(r.left + r.width / 2, r.top + r.height / 2)
		if (!b.contains(hit) && !(panel && !panel.contains(b) && innerWidth < 1024)) out.push(`covered: ${name} by ${hit?.className}`)
		const text = b.querySelector('.button-vue__text')
		if (text && b.closest('.medication-detail__actions')) {
			if (text.scrollWidth > text.clientWidth + 1) out.push(`cut: ${name}`)
			const range = document.createRange()
			range.selectNodeContents(text)
			if (new Set([...range.getClientRects()].map((c) => Math.round(c.top))).size > 1) out.push(`broken over lines: ${name}`)
		}
	}
	return out
}"""


def open_row(page):
    page.goto(APP, wait_until="domcontentloaded")
    page.get_by_text(PRODUCT, exact=True).first.click(timeout=60_000)
    page.get_by_role("button", name="Editar", exact=True).click()
    page.locator("form.medication-detail").wait_for()


def main():
    with sync_playwright() as playwright:
        browser = playwright.chromium.launch()
        context = browser.new_context(viewport={"width": 1280, "height": 900}, locale="es-CL")
        page = context.new_page()
        page.goto(APP)
        page.fill("#user", "admin")
        page.fill("#password", "admin")
        page.click("button[type=submit]")
        page.wait_for_url(f"{APP}**", timeout=90_000)

        for width in (1280, 390):
            page.set_viewport_size({"width": width, "height": 844 if width == 390 else 900})
            startup_screen(page, width)

        page.set_viewport_size({"width": 1280, "height": 900})
        made = page.evaluate(
            """async (body) => (await fetch('/index.php/apps/farmacia/medications', { method: 'POST',
                headers: { 'Content-Type': 'application/json', requesttoken: OC.requestToken }, body: JSON.stringify(body) })).status""",
            {"codigo": f"F-{RUN}", "producto": PRODUCT, "categoryId": 1, "ges": [], "restricciones": [], "abastece": []},
        )
        check(f"a Medicamento to edit is created ({made})", made == 200)

        held = []
        for width in (390, 1024, 1280, 1366, 1440):
            page.set_viewport_size({"width": width, "height": 844 if width == 390 else 900})
            page.goto(APP, wait_until="domcontentloaded")
            page.get_by_text(PRODUCT, exact=True).first.wait_for(timeout=60_000)
            found = page.evaluate(LAYOUT)
            check(f"{width}, panel closed: {found or 'no layout fault'}", not found)
            open_row(page)
            page.route("**/apps/farmacia/medications/*", lambda route: held.append(route))
            page.locator("form.medication-detail button[type=submit]").click()
            busy(page, "Guardar", f"guardar-{width}")
            if width >= 1024:
                found = page.evaluate(LAYOUT)
                check(f"{width}, form open and busy: {found or 'no layout fault'}", not found)
            while not held:
                page.wait_for_function("true")
            held.pop().continue_()
            page.locator("form.medication-detail").wait_for(state="detached")
            page.unroute("**/apps/farmacia/medications/*")
            check(f"{width}: the save ends and the ficha is back", page.get_by_role("button", name="Editar", exact=True).count() == 1)

        for width in (1280, 390):
            page.set_viewport_size({"width": 1280, "height": 900})
            page.goto(APP, wait_until="domcontentloaded")
            page.get_by_role("button", name="Importar planilla").click(timeout=60_000)
            page.set_input_files("input[type=file]", {"name": "ficticia.csv", "mimeType": "text/csv", "buffer": PLANILLA.encode()})
            page.locator(".import-page__review", has_text="Revisar").click()
            page.get_by_role("button", name="Nuevos (1)").click()
            page.locator(".import-page__rows").get_by_role("button", name="Editar").click()
            page.set_viewport_size({"width": width, "height": 844 if width == 390 else 900})
            page.route("**/apps/farmacia/import/rows/*", lambda route: held.append(route))
            page.locator("form.medication-detail button[type=submit]").click()
            busy(page, "Guardar fila", f"guardar-fila-{width}")
            while not held:
                page.wait_for_function("true")
            held.pop().continue_()
            page.locator("form.medication-detail").wait_for(state="detached")
            page.unroute("**/apps/farmacia/import/rows/*")
        browser.close()
    print(f"{len(failures)} failure(s)")
    return 1 if failures else 0


if __name__ == "__main__":
    sys.exit(main())
