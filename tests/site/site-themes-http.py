#!/usr/bin/env python3
"""Check the standard website theme and a complete dark theme in Chromium: contrast of all visible text, focus rings and the Bootstrap 5 controls that follow the theme properties."""

from __future__ import annotations

import importlib.util
import re
import sys
import threading
import time
import urllib.parse
from pathlib import Path

ROOT = Path(__file__).resolve().parents[2]
# A dark theme to check; the complete fixture by default, or a theme file given as argument.
DARK_THEME = Path(sys.argv[1]).resolve() if len(sys.argv) > 1 else ROOT / "tests/site/fixtures/themes/dark.css"


def load(name: str, path: Path):
    spec = importlib.util.spec_from_file_location(name, path)
    module = importlib.util.module_from_spec(spec)
    spec.loader.exec_module(module)
    return module


accessibility = load("dewawi_accessibility", ROOT / "tests/site/accessibility-http.py")
frontend = accessibility.load_frontend_module()

SAMPLES = """<section class="dw-band py-5"><div class="container">
<p id="text-link">Please read the <a href="#terms">delivery terms</a> before ordering.</p>
<table class="table"><tbody><tr><th scope="row">Cooling capacity</th><td>2.5 kW</td></tr><tr><th scope="row">Voltage</th><td>230 V</td></tr></tbody></table>
<div class="card"><div class="card-body"><h3 class="card-title h5">Product card</h3><p class="card-text">Compact unit for commercial use.</p></div></div>
<form class="mt-3" novalidate><label class="form-label" for="theme-input">Name</label><input id="theme-input" class="form-control" value="Example">
<label class="form-label" for="theme-select">Country</label><select id="theme-select" class="form-select"><option>Germany</option><option>Austria</option></select>
<div class="form-check"><input id="theme-check" class="form-check-input" type="checkbox" checked><label class="form-check-label" for="theme-check">I accept the privacy policy.</label></div>
<div class="dw-field__error text-danger" id="theme-error">Please fill in this field.</div>
<input id="theme-invalid" class="form-control is-invalid" aria-label="Postcode" value="1"><div class="invalid-feedback d-block">Enter a valid postcode.</div></form>
<p class="mt-3"><button class="btn btn-primary" id="theme-primary" type="button">Send</button> <button class="btn btn-info" id="theme-accent" type="button">Send inquiry</button> <button class="btn btn-outline-primary" id="theme-outline" type="button">Details</button> <button class="btn btn-outline-secondary" id="theme-secondary" type="button">Search</button> <button type="button" class="btn-close" id="theme-close" aria-label="Close"></button></p>
<div class="inquiry-review p-3"><p>Summary of the inquiry.</p></div>
<p class="inquiry-equipment-switch-hint">The choice was adapted to the selected unit.</p><p class="inquiry-equipment-fluid">Suitable for the selected fluid.</p><p class="text-muted">Prices excluding VAT.</p>
</div></section>"""


class ThemeHandler(frontend.FixtureHandler):
    def do_GET(self) -> None:
        parsed = urllib.parse.urlsplit(self.path)
        if parsed.path == "/theme.css":
            self.send_body(DARK_THEME.read_bytes(), "text/css")
            return
        if parsed.path == "/themed":
            dark = "dark" in urllib.parse.parse_qs(parsed.query)
            page = self.fixture_page("/", True)
            page = page.replace('<html lang="en">', '<html lang="en" data-bs-theme="%s">' % ("dark" if dark else "light"), 1)
            if dark:
                page = page.replace('<link rel="stylesheet" href="/css/shop.css">', '<link rel="stylesheet" href="/css/shop.css"><link rel="stylesheet" href="/theme.css">', 1)
            page = page.replace("</main>", SAMPLES + "</main>", 1)
            self.send_body(page.encode(), "text/html; charset=utf-8")
            return
        super().do_GET()


# Contrast of every visible text node against the composited backgrounds behind it (WCAG 1.4.3), and of focus rings (1.4.11).
CONTRAST = r"""
function rgba(value){const parts=(value.match(/[\d.]+/g)||[]).map(Number);return parts.length<3?null:[parts[0],parts[1],parts[2],parts.length>3?parts[3]:1]}
function over(top,bottom){const a=top[3];return [top[0]*a+bottom[0]*(1-a),top[1]*a+bottom[1]*(1-a),top[2]*a+bottom[2]*(1-a),1]}
function luminance(c){return c.slice(0,3).map(v=>{v/=255;return v<=.03928?v/12.92:Math.pow((v+.055)/1.055,2.4)}).reduce((s,v,i)=>s+v*[.2126,.7152,.0722][i],0)}
function ratio(a,b){const x=[luminance(a),luminance(b)].sort((p,q)=>q-p);return (x[0]+.05)/(x[1]+.05)}
function background(element){const chain=[];for(let node=element;node;node=node.parentElement){const style=getComputedStyle(node);if(style.backgroundImage!=='none'&&!/^url\("data:image\/svg/.test(style.backgroundImage))return null;chain.unshift(rgba(style.backgroundColor))}
 let color=getComputedStyle(document.documentElement).colorScheme.includes('dark')?[18,18,18,1]:[255,255,255,1];for(const layer of chain){if(layer&&layer[3]>0)color=over(layer,color)}return color}
function visible(element){if(element.closest('[hidden],.visually-hidden,.collapse:not(.show),.modal:not(.show),.carousel-item:not(.active),[aria-hidden=true],script,style,noscript'))return false;const style=getComputedStyle(element);return style.visibility!=='hidden'&&style.display!=='none'&&parseFloat(style.opacity)>0&&element.getClientRects().length>0}
const failures=[];let texts=0;
for(const element of document.querySelectorAll('body *')){
 if(![...element.childNodes].some(n=>n.nodeType===3&&n.textContent.trim()))continue;
 if(!visible(element)||element.disabled)continue;
 const bg=background(element);if(!bg)continue;
 const style=getComputedStyle(element);const fg=over(rgba(style.color),bg);
 const size=parseFloat(style.fontSize),bold=parseInt(style.fontWeight,10)>=700;const needed=size>=24||(bold&&size>=18.66)?3:4.5;
 texts++;const value=ratio(fg,bg);if(value<needed)failures.push(element.tagName+'.'+String(element.className).slice(0,40)+' "'+element.textContent.trim().slice(0,30)+'" '+value.toFixed(2));
}
return {texts,failures};
"""


def text_contrast(driver, counter, label: str) -> None:
    result = driver.execute(CONTRAST)
    accessibility.check(result["texts"] >= 40, f"{label}: too few text elements were measured ({result['texts']})", counter)
    accessibility.check(not result["failures"], f"{label}: text below the required contrast: " + "; ".join(result["failures"][:8]), counter)


def focus_contrast(driver, counter, label: str, selector: str) -> None:
    driver.execute("document.querySelector(arguments[0]).focus()", [selector])
    value = driver.execute(CONTRAST.split("const failures")[0] + """
const element=document.activeElement,style=getComputedStyle(element);const bg=background(element.parentElement);
return {ring:ratio(over(rgba(style.outlineColor),bg),bg),width:parseFloat(style.outlineWidth),border:style.borderColor};""")
    accessibility.check(value["width"] >= 3 and value["ring"] >= 3, f"{label}: focus ring of {selector} is not visible enough ({value})", counter)


def hover(driver, selector: str) -> None:
    element = driver.element(selector)
    driver.command("POST", "/actions", {"actions": [{"type": "pointer", "id": "mouse", "parameters": {"pointerType": "mouse"},
                                                       "actions": [{"type": "pointerMove", "origin": {accessibility.ELEMENT_KEY: element}, "x": 0, "y": 0}]}]})


def style(driver, selector: str, prop: str, pseudo: str | None = None) -> str:
    return driver.execute("return getComputedStyle(document.querySelector(arguments[0]),arguments[2]).getPropertyValue(arguments[1]).trim()", [selector, prop, pseudo])


def color(driver, value: str) -> str:
    # Normalizes any CSS color to the browser's rgb() form for comparison.
    return driver.execute("const s=document.createElement('span');s.style.color=arguments[0];document.body.appendChild(s);const c=getComputedStyle(s).color;s.remove();return c", [value])


def main() -> int:
    frontend.FixtureHandler.assets = frontend.load_assets()
    server = frontend.ThreadingHTTPServer(("127.0.0.1", 0), ThemeHandler)
    thread = threading.Thread(target=server.serve_forever, daemon=True)
    thread.start()
    origin = f"http://127.0.0.1:{server.server_port}"
    theme = DARK_THEME.read_text()
    variables = dict(re.findall(r"(--dw-site-[a-z-]+):\s*([^;]+);", theme))
    driver = accessibility.WebDriver()
    counter = [0]
    try:
        for mode in ("light", "dark"):
            for width in (390, 1280):
                driver.emulate_viewport(width)
                driver.navigate(origin + "/themed" + ("?dark=1" if mode == "dark" else ""))
                label = f"{mode} {width}px"
                accessibility.check(driver.execute("return document.documentElement.dataset.bsTheme") == mode, f"{label}: color mode not set", counter)
                text_contrast(driver, counter, label)
                for selector in ("#theme-input", "#theme-primary", "#text-link a", "footer a"):
                    focus_contrast(driver, counter, label, selector)
                driver.execute("document.getElementById('theme-input').focus()")
                time.sleep(.4)  # Bootstrap animates the border and shadow of fields.
                accessibility.check(style(driver, "#theme-input", "border-color") == color(driver, "var(--dw-site-color-focus)"), f"{label}: field focus does not use the theme focus color", counter)
                accessibility.check("underline" in style(driver, "#text-link a", "text-decoration-line"), f"{label}: link in running text is not underlined", counter)
                accessibility.check("underline" not in style(driver, ".dw-main-nav .nav-link", "text-decoration-line"), f"{label}: navigation link is underlined", counter)
                for selector, prop, expected in [
                    ("#theme-primary", "background-color", "--dw-site-color-primary"),
                    ("#theme-primary", "color", "--dw-site-color-primary-text"),
                    ("#theme-accent", "background-color", "--dw-site-color-accent"),
                    ("#theme-outline", "color", "--dw-site-color-primary"),
                    ("#theme-secondary", "color", "--dw-site-color-text-muted"),
                    ("#theme-check", "background-color", "--dw-site-color-primary"),
                    ("#theme-error", "color", "--dw-site-color-danger"),
                    ("#theme-invalid", "border-color", "--dw-site-color-danger"),
                    ("body", "background-color", "--dw-site-color-surface"),
                    ("body", "color", "--dw-site-color-text"),
                    (".dw-band", "background-color", "--dw-site-color-surface-alt"),
                    ("footer", "background-color", "--dw-site-color-footer"),
                ]:
                    actual = style(driver, selector, prop)
                    accessibility.check(actual == color(driver, f"var({expected})"), f"{label}: {selector} {prop} {actual} does not follow {expected}", counter)
                    if mode == "dark" and expected in variables:
                        accessibility.check(actual == color(driver, variables[expected]), f"{label}: {selector} {prop} ignores the theme value of {expected}", counter)
                hover(driver, "#theme-primary")
                time.sleep(.4)
                accessibility.check(style(driver, "#theme-primary", "background-color") == color(driver, "var(--dw-site-color-primary-hover)"), f"{label}: primary hover does not follow the theme", counter)
                hover(driver, "#theme-accent")
                time.sleep(.4)
                accessibility.check(style(driver, "#theme-accent", "background-color") == color(driver, "var(--dw-site-color-accent-hover)"), f"{label}: accent hover does not follow the theme", counter)
                select_arrow = style(driver, "#theme-select", "background-image")
                accessibility.check(("dee2e6" in select_arrow) == (mode == "dark") and "svg" in select_arrow, f"{label}: select arrow does not match the color mode", counter)
                close_filter = style(driver, "#theme-close", "filter")
                accessibility.check((close_filter != "none") == (mode == "dark"), f"{label}: close button icon does not match the color mode", counter)
                accessibility.check(driver.execute("return document.documentElement.scrollWidth<=document.documentElement.clientWidth"), f"{label}: horizontal overflow", counter)
                accessibility.check(driver.execute("return window.fixtureErrors.length===0"), f"{label}: browser errors", counter)
    finally:
        driver.close()
        server.shutdown()
        server.server_close()
        thread.join(timeout=5)
    print(f"PASS: {counter[0]} Chromium standard and dark theme contrast, focus, color mode and component checks")
    return 0


if __name__ == "__main__":
    raise SystemExit(main())
