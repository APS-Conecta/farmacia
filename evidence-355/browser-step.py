# SPDX-FileCopyrightText: 2026 APS Conecta
# SPDX-License-Identifier: AGPL-3.0-or-later
"""The browser step of APS-Conecta/farmacia#355, on the throwaway instance (make instance-up, `npm run build` first).

Usage: fields-step.py <folder for the pictures>. It measures every field, button and text of the forms against the
edge of the panel that holds them, prints one line per failure and ends 1 when there is one.
"""

import json
import sys
import time
from pathlib import Path

from playwright.sync_api import Error as PlaywrightError
from playwright.sync_api import sync_playwright

BASE = "http://localhost:8090"
APP = f"{BASE}/index.php/apps/farmacia/"
SIZES = {390: 844, 1024: 768, 1280: 900, 1366: 768, 1440: 900}
SHOTS = Path(sys.argv[1])
RUN = str(int(time.time()))
PRODUCT = f"Ficticio {RUN}"
CATEGORY = f"Categoría ficticia {RUN} de medicamentos para comprobar el ancho de los campos con un nombre muy largo"
LEVEL = f"Nivel ficticio {RUN} de lactancia para comprobar el ancho de los campos con un nombre muy largo"
CHANNEL = f"Canal ficticio {RUN[-5:]} de la red para comprobar el ancho de los campos con un nombre muy largo"
UNKNOWN = f"Desconocida {RUN} de medicamentos para comprobar el ancho de los botones con un nombre muy largo"
ROW = f"Ficticio de planilla {RUN}"
PLANILLA = f"Código;Producto;Categoría\nP-{RUN};{ROW};{UNKNOWN}\n"
LONG = "Texto ficticio largo que no cabe entero en el campo y que sigue y sigue hasta pasar el borde"

failures = []


def check(what, passed):
    print(("ok    " if passed else "FAIL  ") + what)
    if not passed:
        failures.append(what)


# Every field, button and text inside the form, against the inner edge of the box that holds the form. A text's own
# lines are read through a Range; one that its field cuts with an ellipsis counts up to the edge of that field.
MEASURE = """(selector) => {
	const form = document.querySelector(selector)
	if (!form) return { faults: [`no element matches ${selector}`], counted: 0, wide: {} }
	const holder = form.closest('.app-sidebar, .modal-container, .app-content')
	const faults = []
	for (let box = form; box && box !== document.body; box = box.parentElement) {
		if (getComputedStyle(box).overflowX !== 'hidden' && box.scrollWidth > box.clientWidth + 1 && box.clientWidth) {
			faults.push(`sideways scroll: ${box.className || box.tagName} ${box.scrollWidth} > ${box.clientWidth}`)
		}
	}
	if (document.documentElement.scrollWidth > innerWidth) faults.push('sideways scroll: page')
	const left = Math.max(0, holder.getBoundingClientRect().left)
	const right = Math.min(innerWidth, holder.getBoundingClientRect().left + holder.clientWidth)
	const inside = (r) => r.left >= left - 1 && r.right <= right + 1
	const fields = [...form.querySelectorAll('.input-field, .textarea, .v-select, .checkbox-radio-switch, button')]
		.filter((el) => el.checkVisibility() && el.getBoundingClientRect().width > 0)
	if (fields.length === 0) faults.push(`no field found in ${selector}`)
	const wide = {}
	for (const el of fields) {
		const r = el.getBoundingClientRect()
		const name = (el.querySelector('label')?.innerText || el.innerText || el.ariaLabel || el.className).trim().slice(0, 40)
		wide[name] = [Math.round(r.left), Math.round(r.right)]
		if (!inside(r)) faults.push(`field: ${name} ends at ${Math.round(r.right)}, the panel at ${Math.round(right)}`)
	}
	const walker = document.createTreeWalker(form, NodeFilter.SHOW_TEXT)
	let texts = 0
	for (let node = walker.nextNode(); node; node = walker.nextNode()) {
		const el = node.parentElement
		if (!node.data.trim() || !el.checkVisibility({ visibilityProperty: true }) || el.closest('.hidden-visually')) continue
		texts++
		const range = document.createRange()
		range.selectNodeContents(node)
		for (const line of range.getClientRects()) {
			let end = line.right
			for (let box = el; box !== form; box = box.parentElement) {
				if (getComputedStyle(box).textOverflow === 'ellipsis') end = Math.min(end, box.getBoundingClientRect().right)
			}
			if (line.left < left - 1 || end > right + 1) {
				faults.push(`text: ${node.data.trim().slice(0, 40)} ends at ${Math.round(end)}, the panel at ${Math.round(right)}`)
				break
			}
		}
	}
	return { faults, counted: fields.length, texts, wide, panel: [Math.round(left), Math.round(right)] }
}"""


# Sideways scroll, words broken inside, and buttons that are covered or out of reach.
LAYOUT = """() => {
	const out = []
	if (document.documentElement.scrollWidth > innerWidth) out.push('sideways scroll')
	const root = document.querySelector('#content-vue')
	const shown = (el) => el.checkVisibility({ visibilityProperty: true, opacityProperty: true })
		&& !el.closest('.app-navigation--closed, [inert], [aria-hidden="true"], .hidden-visually')
	const buttons = [...root.querySelectorAll('button')].filter(shown)
	if (buttons.length === 0) out.push('no button found')
	const panel = root.querySelector('.app-sidebar')
	for (const b of buttons) {
		b.scrollIntoView({ block: 'center', inline: 'nearest' })
		const r = b.getBoundingClientRect()
		if (r.width === 0) continue
		const name = b.innerText.trim() || b.ariaLabel || b.className
		if (r.left < -1 || r.right > innerWidth + 1) { out.push(`unreachable: ${name}`); continue }
		const hit = document.elementFromPoint(r.left + r.width / 2, r.top + r.height / 2)
		if (!b.contains(hit)) out.push(`covered: ${name} by ${hit?.className}`)
	}
	for (const el of (panel ?? root).querySelectorAll('label, legend, button, p, th, td, .vs__selected')) {
		if (!shown(el)) continue
		const walker = document.createTreeWalker(el, NodeFilter.SHOW_TEXT)
		for (let node = walker.nextNode(); node; node = walker.nextNode()) {
			for (const word of node.data.matchAll(/[\\p{L}\\p{N}]+/gu)) {
				const range = document.createRange()
				range.setStart(node, word.index)
				range.setEnd(node, word.index + word[0].length)
				if (new Set([...range.getClientRects()].map((c) => Math.round(c.top))).size > 1) out.push(`broken: ${word[0]}`)
			}
		}
	}
	return out
}"""


def layout(page, where):
    found = page.evaluate(LAYOUT)
    check(f"{where}: {found or 'no sideways scroll, broken word, or covered button'}", not found)


# The panel slides in when the window narrows.
SETTLED = """() => { const r = document.querySelector('.app-sidebar')?.getBoundingClientRect()
	return !r || (r.left >= 0 && r.right <= innerWidth + 1) }"""


def measure(page, where, selector="form.medication-detail"):
    page.wait_for_function(SETTLED)
    found = page.evaluate(MEASURE, selector)
    check(f"{where}: {found['counted']} fields and buttons end inside {found.get('panel')}", not found["faults"])
    for fault in found["faults"]:
        print("        " + fault)
    (SHOTS / f"{where.replace(' ', '-').replace(',', '')}.json").write_text(json.dumps(found, ensure_ascii=False, indent=1))


def post(page, path, body):
    status, answer = page.evaluate(
        """async ([path, body]) => { const r = await fetch('/index.php/apps/farmacia' + path, { method: 'POST',
            headers: { 'Content-Type': 'application/json', requesttoken: OC.requestToken }, body: JSON.stringify(body) })
            return [r.status, await r.json()] }""",
        [path, body],
    )
    check(f"POST {path} answers {status}", status in (200, 201))
    return answer


def resize(page, width):
    page.set_viewport_size({"width": width, "height": SIZES[width]})


def editing(page):
    """The form of a Medicamento with long values, and in the same windows the filters and the print dialog."""
    for width in SIZES:
        resize(page, width)
        page.goto(APP, wait_until="domcontentloaded")
        page.locator(".medication-list").get_by_text(PRODUCT).first.wait_for()
        layout(page, f"{width}, panel closed")
        page.locator(".medication-list").get_by_text(PRODUCT).first.click()
        page.get_by_role("button", name="Editar", exact=True).click()
        form = page.locator("form.medication-detail")
        form.wait_for()
        chosen = form.locator(".vs__selected", has_text=CATEGORY)
        chosen.wait_for()
        measure(page, f"{width}, form")
        page.screenshot(path=str(SHOTS / f"form-{width}.png"))
        chosen.scroll_into_view_if_needed()
        page.screenshot(path=str(SHOTS / f"category-{width}.png"))
        if width >= 1024:
            layout(page, f"{width}, form open")
        # Refused, and left with changes: the texts of the problems and of the question.
        form.get_by_label("Producto (obligatorio)").fill("")
        form.locator("button[type=submit]").click()
        form.locator("[data-invalid]").first.wait_for()
        measure(page, f"{width}, form refused")
        form.get_by_role("button", name="Cancelar").click()
        form.get_by_text("Tienes cambios sin guardar.").wait_for()
        measure(page, f"{width}, form asking")
        page.goto(APP, wait_until="domcontentloaded")
        page.locator(".filter-banner").wait_for()
        measure(page, f"{width}, filters", ".filter-banner")
        page.get_by_role("button", name="Imprimir").first.click()
        page.locator(".farmacia-print-dialog__options").wait_for()
        measure(page, f"{width}, print", ".farmacia-print-dialog__options")
        page.keyboard.press("Escape")


def pages(page):
    """The pages whose fields sit in no panel."""
    page.goto(APP, wait_until="domcontentloaded")
    for name, selector in (("Trazadores", ".trazadores-page"), ("Categorías", ".vocabulary-page")):
        resize(page, 1280)
        page.locator(".app-navigation").get_by_text(name, exact=True).click()
        page.locator(selector).wait_for()
        for width in SIZES:
            resize(page, width)
            measure(page, f"{width}, {name}", selector)
            page.screenshot(path=str(SHOTS / f"{name}-{width}.png"))


def planilla_row(page):
    """A row of a planilla whose category is unknown: the form offers a button named after it."""
    resize(page, 1280)
    page.goto(APP, wait_until="domcontentloaded")
    page.get_by_role("button", name="Importar planilla").click()
    page.set_input_files("input[type=file]", {"name": "ficticia.csv", "mimeType": "text/csv", "buffer": PLANILLA.encode()})
    page.locator(".import-page__review", has_text="Revisar").click()
    page.locator(".import-page__groups").wait_for()
    page.screenshot(path=str(SHOTS / "import.png"))
    page.locator(".import-page__groups button", has_text="Con problemas").click()
    page.locator(".import-page__rows").get_by_role("button", name="Corregir").click()
    page.get_by_role("button", name=f"Crear la categoría «{UNKNOWN}»").wait_for()
    for width in SIZES:
        resize(page, width)
        measure(page, f"{width}, row form")
        page.locator("form.medication-detail button", has_text="Crear la categoría").scroll_into_view_if_needed()
        page.screenshot(path=str(SHOTS / f"row-{width}.png"))


def main():
    with sync_playwright() as playwright:
        browser = playwright.chromium.launch()
        page = browser.new_context(viewport={"width": 1280, "height": 900}, locale="es-CL").new_page()
        page.set_default_timeout(20_000)
        # Nextcloud's welcome covers the app on a fresh account.
        page.route("**/firstrunwizard/**", lambda route: route.abort())
        page.on("dialog", lambda dialog: dialog.accept())
        page.goto(APP)
        page.fill("#user", "admin")
        page.fill("#password", "admin")
        page.click("button[type=submit]")
        page.wait_for_url(f"{APP}**", timeout=90_000)
        ident = next(c["id"] for c in post(page, "/categories", {"label": CATEGORY}) if c["label"] == CATEGORY)
        level = next(v["id"] for v in post(page, "/levels", {"label": LEVEL}) if LEVEL in v.values())
        channel = next(c["id"] for c in post(page, "/abastece", {"label": CHANNEL}) if c["label"] == CHANNEL)
        texts = {k: LONG for k in ("presentacion", "programa", "pregnancyNote", "breastfeedingNote")}
        post(page, "/medications", {"codigo": f"F-{RUN}", "producto": PRODUCT, "categoryId": ident, "ges": [],
                                    "restricciones": [], "abastece": [channel], "breastfeedingLevelId": level, "farmaco": PRODUCT, **texts})

        for step in (editing, pages, planilla_row):
            try:
                step(page)
            except PlaywrightError as error:
                page.screenshot(path=str(SHOTS / f"stopped-{step.__name__}.png"))
                check(f"{step.__name__} runs to its end: {error}", False)
        browser.close()
    print(f"{len(failures)} failure(s)")
    return 1 if failures else 0


if __name__ == "__main__":
    sys.exit(main())
