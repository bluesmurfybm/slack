#!/usr/bin/env python3
# -*- coding: utf-8 -*-
"""
블루소프트 견적서 빌더
  python3 build_quote.py spec.json [-o 출력.xlsx] [--assets ./assets]

spec.json 하나로 아래 4개 시트를 생성한다.
  1) 견적서          - 고객 제출용 1페이지 견적서 (로고/직인 포함)
  2) 견적상세내역     - 산출 근거 (구분/항목/단위/수량/단가/금액/소요일수)
  3) 원가산출_공공    - SW기술자 노임단가 방식 (직접인건비+제경비+기술료+직접경비)
  4) 원가산출_내부    - 실투입 M/D 기반 원가·마진 검토 (내부 전용)
"""
import json, sys, os, argparse, datetime, re

from openpyxl import Workbook
from openpyxl.styles import Font, PatternFill, Alignment, Border, Side
from openpyxl.utils import get_column_letter
from openpyxl.drawing.image import Image as XLImage
from openpyxl.drawing.spreadsheet_drawing import OneCellAnchor, AnchorMarker
from openpyxl.drawing.xdr import XDRPositiveSize2D
from openpyxl.utils.units import pixels_to_EMU
from openpyxl.worksheet.page import PageMargins
from openpyxl.cell.rich_text import CellRichText, TextBlock
from openpyxl.cell.text import InlineFont

FONT = "Pretendard Medium"    # spec의 "font" 값으로 교체 가능 (예: "나눔바른고딕")
NUM = '_-* #,##0_-;\\-* #,##0_-;_-* \\-_-;_-@'
HDR_FILL = PatternFill("solid", fgColor="FFDAEEF3")
NOTE_FILL = PatternFill("solid", fgColor="FFF2F2F2")
BAR_FILL = PatternFill("solid", fgColor="FFBFBFBF")
SUB_FILL = PatternFill("solid", fgColor="FFF2F2F2")

thin, hair = Side("thin", color="FF000000"), Side("hair", color="FF808080")


def F(sz=10, b=False, color="FF000000"):
    return Font(name=FONT, size=sz, bold=b, color=color)


def A(h="left", v="center", wrap=False):
    return Alignment(horizontal=h, vertical=v, wrap_text=wrap)


def box(l=None, r=None, t=None, b=None):
    return Border(left=l, right=r, top=t, bottom=b)


def put(ws, ref, value=None, font=None, align=None, fill=None, border=None, fmt=None):
    """병합 범위(A1:D1) 또는 단일 셀에 값과 서식을 넣는다. 병합 시 전 셀에 테두리 적용."""
    if ":" in ref:
        ws.merge_cells(ref)
        first = ref.split(":")[0]
        rng = ws[ref]
    else:
        first = ref
        rng = ((ws[ref],),)
    c = ws[first]
    if value is not None:
        c.value = value
    if font: c.font = font
    if align: c.alignment = align
    if fmt: c.number_format = fmt
    for row in rng:
        for cell in row:
            if fill: cell.fill = fill
            if border: cell.border = border
    return c


def rich(desc, sz=10):
    """줄 단위 마크업. 줄이 '**'로 시작하면 그 줄 전체를 굵게 찍는다."""
    plain, blocks = [], []
    for line in str(desc).split("\n"):
        bold = line.lstrip().startswith("**")
        text = line.replace("**", "", 1) if bold else line
        plain.append(text)
        blocks.append(TextBlock(InlineFont(rFont=FONT, sz=sz, b=bold), text + "\n"))
    if not any(b.font.b for b in blocks):
        return "\n".join(plain), "\n".join(plain)
    blocks[-1] = TextBlock(blocks[-1].font, blocks[-1].text.rstrip("\n"))
    return CellRichText(*blocks), "\n".join(plain)


# 견적번호 표기(2610-001) 와 파일명 규칙(20261005_001_...) 둘 다에서 순번을 읽는다
QUOTE_NO_RE = re.compile(r"(?<!\d)(\d{2})(\d{2})-(\d{3})(?!\d)")
FILE_NO_RE = re.compile(r"(?<!\d)\d{2}(\d{2})(\d{2})\d{2}_(\d{3})(?!\d)")


def next_quote_no(date_str, archive_dir=None, used=(), prefix="NO. BLUE"):
    """견적번호를 YYMM-NNN 으로 자동 채번한다.

    date_str   : 'YYYY-MM-DD' 작성일
    archive_dir: 기존 견적서가 모인 폴더(있으면 파일명에서 순번을 읽는다)
    used       : 폴더를 직접 못 읽을 때 넘기는 기존 번호/파일명 목록
    """
    yymm = date_str[2:4] + date_str[5:7]
    seen = set()
    names = list(used)
    if archive_dir and os.path.isdir(archive_dir):
        names += os.listdir(archive_dir)
    for name in names:
        for rx in (QUOTE_NO_RE, FILE_NO_RE):
            m = rx.search(str(name))
            if m and m.group(1) + m.group(2) == yymm:
                seen.add(int(m.group(3)))
                break
    return f"{prefix}{yymm}-{(max(seen) + 1) if seen else 1:03d}"


def disp_len(t):
    """한글·전각은 2, 그 외 1로 센 표시 폭(반각 단위)."""
    return sum(2 if ord(ch) > 0x1100 else 1 for ch in str(t))


def txt_h(text, cap_half, base=15.0, line=13.0, pad=6):
    """줄바꿈 + 표시 폭으로 행 높이 계산. cap_half = 한 줄에 들어가는 반각 수."""
    lines = 0
    for para in str(text).split("\n"):
        lines += max(1, -(-disp_len(para) // cap_half))
    return max(base, lines * line + pad)


# --------------------------------------------------------------------------
# 1) 견적서
# --------------------------------------------------------------------------
# 원본 견적서와 동일한 열 너비 (1=A ... 38=AL)
COL_SCALE = 1.0      # 표 전체 열 폭 배율. 1.0 = 원본 견적서 열 너비. 키우면 세부내용 칸이 가로로 길어져 글자 오른쪽이 텅 빈다
CAP_ITEM = 71        # 세부내용 한 줄에 들어가는 반각 수 (COL_SCALE 반영, 렌더 실측 71)
CAP_FULL = 115       # full:true 행 (실측 115)
CAP_SUP = 37         # 공급자 표 값 칸

COLW = [(1, 1, 0.855), (2, 6, 2.285), (7, 7, 3.570), (8, 16, 2.285), (17, 17, 8.140),
        (18, 18, 2.285), (19, 19, 2.711), (20, 20, 0.711), (21, 21, 2.285), (22, 22, 1.141),
        (23, 23, 1.711), (24, 26, 2.000), (27, 28, 2.285), (29, 32, 1.855), (33, 37, 2.285),
        (38, 38, 3.426), (39, 40, 14.426)]


SUP_TOP = 7          # 공급자 표 시작 행 (7~12, 6행)
SUP_H = 23.0         # 공급자 표 한 행 높이 — 좌측 3블록(각 2행)과 높이를 맞추기 위해 고정
HEAD_ROW = 14        # 세부내용 표 머리 행

SUPPLIER_DEFAULT = {
    "biz_no": "317-81-06202",
    "name": "(주)블루소프트",
    "ceo": "김호영",
    "address": "충북 청주시 청원구 상당로 314\n(내덕동, 청주첨단문화산업단지 344호)",
    "biz_type": "서비스업 / 소프트웨어 개발",
    "contact": "T 043-219-1777    F 043-219-1258    E blue@bluesoft.co.kr",
}


def supplier_table(ws, sup):
    """상단 우측(U~AL, 7~12행)에 공급자 정보 표 6행. 좌측 3블록(각 2행)과 위아래가 정확히 맞는다."""
    rows = [("등 록 번 호", sup.get("biz_no", "")),
            ("상        호", sup.get("name", "")),
            ("대  표  자", sup.get("ceo", "")),
            ("업태 / 종목", sup.get("biz_type", "")),
            ("주        소", sup.get("address", "")),
            ("연   락   처", sup.get("contact", ""))]
    put(ws, f"U{SUP_TOP}:V{SUP_TOP + len(rows) - 1}", "공\n급\n자", F(10, True),
        A("center", "center", True), HDR_FILL, box(thin, thin, thin, thin))
    for i, (lab, val) in enumerate(rows):
        r = SUP_TOP + i
        top = thin if i == 0 else hair
        bot = thin if i == len(rows) - 1 else hair
        ws.row_dimensions[r].height = SUP_H
        put(ws, f"W{r}:Z{r}", lab, F(8, True), A("center"), NOTE_FILL, box(thin, hair, top, bot))
        put(ws, f"AA{r}:AL{r}", val, F(8), A("left", "center", True), border=box(hair, thin, top, bot))


def _total_block(ws, s, lo, hi, first_row):
    """소계 → 할인 → 단수조정 → 합계. 행 번호 dict를 돌려준다."""
    disc = s.get("discount_rate") or 0
    rnd = s.get("rounding") or 0
    keys = ["sub"] + (["disc"] if disc else []) + (["rnd"] if rnd else []) + ["tot"]
    R = {k: first_row + i for i, k in enumerate(keys)}
    labels = {"sub": "소        계",
              "disc": s.get("discount_label") or f"할인 ({disc:.0%})",
              "rnd": "단수조정", "tot": "합        계"}

    def money(col):
        f = {"sub": f"=SUM({col}{lo}:{col}{hi})"}
        if disc:
            f["disc"] = f"=-ROUND({col}{R['sub']}*{disc},0)"
        if rnd:
            prev = f"+{col}{R['disc']}" if disc else ""
            f["rnd"] = f"=-MOD({col}{R['sub']}{prev},{rnd})"
        f["tot"] = "=" + "+".join(f"{col}{R[k]}" for k in keys[:-1])
        return f

    wf, af = money("W"), money("AC")
    # 부가세 : 합계는 견적가 기준으로 직접 계산하고, 마지막 조정행이 차액을 흡수해 세로 합도 맞춘다
    vf = {"sub": f"=SUM(AI{lo}:AI{hi})", "tot": f"=ROUND(AC{R['tot']}*10%,0)"}
    if disc:
        vf["disc"] = f"=-ROUND(AI{R['sub']}*{disc},0)"
    adj = keys[-2]                       # 마지막 조정 행이 반올림 차액을 흡수한다
    if adj != "sub":
        others = "+".join(f"AI{R[k]}" for k in keys[:-1] if k != adj)
        vf[adj] = f"=ROUND(AC{R['tot']}*10%,0)-({others})"

    for i, k in enumerate(keys):
        rr = R[k]
        last = (k == "tot")
        ws.row_dimensions[rr].height = 24.0 if last else 20.0
        fill = HDR_FILL if last else (SUB_FILL if k == "sub" else None)
        bot = thin if last else hair
        put(ws, f"B{rr}:V{rr}", labels[k], F(10, last or k == "sub"), A("center"),
            fill, box(thin, hair, hair, bot))
        for ref, col, fm, l, rgt in ((f"W{rr}:AB{rr}", "W", wf, hair, hair),
                                     (f"AC{rr}:AH{rr}", "AC", af, hair, hair),
                                     (f"AI{rr}:AL{rr}", "AI", vf, hair, thin)):
            put(ws, ref, fm.get(k), F(9), A("center"),      # 볼드는 폭이 모자라 ### 가 된다
                fill, box(l, rgt, hair, bot), fmt=NUM)
    return R


def sheet_quote(wb, s, dref=None, mode="detail"):
    """mode='merged' : 세부내용을 한 덩어리로 묶고 금액 1줄
       mode='detail' : 대분류마다 금액 표시"""
    ws = wb.create_sheet("견적서" if mode == "merged" else "견적서-상세금액본")
    ws.sheet_view.showGridLines = False
    for lo_c, hi_c, w in COLW:
        for i in range(lo_c, hi_c + 1):
            ws.column_dimensions[get_column_letter(i)].width = round(w * COL_SCALE, 3)
    ws.column_dimensions["A"].hidden = True

    for r, h in {1: 5.25, 2: 5.25, 3: 5.25, 4: 5.25, 5: 12.75, 6: 16.5,
                 HEAD_ROW - 1: 9.0, HEAD_ROW: 24.0}.items():
        ws.row_dimensions[r].height = h
    for r in range(SUP_TOP, SUP_TOP + 6):          # 공급자 표가 없어도 좌우 높이는 같게
        ws.row_dimensions[r].height = SUP_H

    put(ws, "P1:X5", "견 적 서", F(20, True), A("center", "center"))
    sup = s.get("supplier")
    if sup is not None:
        supplier_table(ws, {**SUPPLIER_DEFAULT, **sup})
    put(ws, "B6:H6", s["quote_no"], F(9, True), A("left"), border=box(b=thin))

    # 좌측 3블록은 각각 2행씩 차지해 우측 공급자 표(6행)와 위아래가 정확히 맞는다
    rows = [("업체명", s["client"] + "  (귀하)", "I{a}:S{b}", None, None),
            ("건   명", s["project"], "I{a}:S{b}", None, None),
            ("금   액", None, "I{a}:P{b}", "Q{a}:S{b}", "(VAT포함)")]
    amount_ref = None
    for i, (label, val, vref, xref, xval) in enumerate(rows):
        a = SUP_TOP + i * 2
        b = a + 1
        tb = thin if i > 0 else None
        for rr in (a, b):
            for cc in range(2, 20):
                ws.cell(row=rr, column=cc).border = box(t=tb if rr == a else None,
                                                        b=thin if rr == b else None)
        put(ws, f"B{a}:G{b}", label, F(10), A("left"), border=box(t=tb, b=thin))
        put(ws, f"H{a}:H{b}", ":", F(10), A("left"), border=box(t=tb, b=thin))
        put(ws, vref.format(a=a, b=b), val, F(10, True), A("right", "center", True),
            border=box(t=tb, b=thin), fmt=NUM if i == 2 else "@")
        if xref:                       # (VAT포함) — 값 뒤에 이어 붙고 오른쪽 끝에서 끝난다
            put(ws, xref.format(a=a, b=b), xval, F(9, True), A("right"), border=box(t=tb, b=thin))
        if i == 2:
            amount_ref = f"I{a}"

    # ---- 표 머리 ----
    H = HEAD_ROW
    for ref, label, l, r_ in ((f"B{H}:V{H}", "세부내용", thin, hair),
                              (f"W{H}:AB{H}", "공급가", hair, hair),
                              (f"AC{H}:AH{H}", "견적가", hair, hair),
                              (f"AI{H}:AL{H}", "부가세", hair, thin)):
        put(ws, ref, label, F(10, True), A("center"), HDR_FILL, box(l, r_, thin, thin))

    # ---- 품목 구성 ----
    priced = [it for it in s["items"] if it.get("amount") is not None]
    if mode == "merged":
        # 상세금액본과 같은 줄 구성. 금액은 뒤에서 세로 병합해 합계 1개만 찍는다
        # hide_in_quote 항목은 고객 제출본에서 감춘다 (금액은 총액에 그대로 포함)
        src = [dict(it, amount=None, _priced=it.get("amount") is not None)
               for it in s["items"] if not it.get("hide_in_quote")]
        seq = 0                      # 숨긴 항목 때문에 생긴 번호 공백을 메운다
        for it in src:
            if it.get("_priced"):
                seq += 1
                it["desc"] = re.sub(r"^(\*\*\s*)\d+\.", rf"\g<1>{seq}.", it["desc"], count=1)
        fsz, cap, line = s.get("item_font", 10), CAP_ITEM, 15.0
    else:
        src, fsz, cap, line = [], s.get("item_font", 10), CAP_ITEM, 15.0
        n = 0
        for it in s["items"]:
            it = dict(it)
            if it.get("amount") is not None:
                if dref and len(dref["subs"]) == len(priced):
                    it["amount"] = f"=견적상세내역!G{dref['subs'][n]}"
                n += 1
            src.append(it)

    r = H + 1
    first_item, amount_rows = r, []
    for it in src:
        body, plain = rich(it["desc"], sz=fsz)
        amt, full = it.get("amount"), it.get("full", False)
        ws.row_dimensions[r].height = txt_h(plain, 105 if full else cap,
                                            base=18, line=line, pad=10)
        put(ws, f"B{r}:{'AL' if full else 'V'}{r}", body, F(fsz),
            A("left", "center", True), border=box(thin, thin if full else hair, hair, hair))
        if full:
            r += 1
            continue
        if amt is None:
            if it.get("_priced"):
                amount_rows.append(r)          # 합본 : 금액은 비우고 행 번호만 기록
            else:
                for ref, rgt in ((f"W{r}:AB{r}", hair), (f"AC{r}:AH{r}", hair), (f"AI{r}:AL{r}", thin)):
                    put(ws, ref, None, F(9), A("center"), border=box(hair, rgt, hair, hair), fmt=NUM)
        else:
            amount_rows.append(r)
            put(ws, f"W{r}:AB{r}", amt, F(9), A("center"), border=box(hair, hair, hair, hair), fmt=NUM)
            put(ws, f"AC{r}:AH{r}", f"=ROUNDDOWN(W{r}*{it.get('rate', 1)},0)", F(9), A("center"),
                border=box(hair, hair, hair, hair), fmt=NUM)
            put(ws, f"AI{r}:AL{r}", f"=ROUND(AC{r}*10%,0)", F(9), A("center"),
                border=box(hair, thin, hair, hair), fmt=NUM)
        r += 1

    if mode == "merged" and amount_rows:
        lo_p, hi_p = amount_rows[0], amount_rows[-1]
        total = f"=견적상세내역!G{dref['sub']}" if dref else sum(b["amount"] for b in priced)
        for ref, val, rgt in ((f"W{lo_p}:AB{hi_p}", total, hair),
                              (f"AC{lo_p}:AH{hi_p}", f"=ROUNDDOWN(W{lo_p},0)", hair),
                              (f"AI{lo_p}:AL{hi_p}", f"=ROUND(AC{lo_p}*10%,0)", thin)):
            put(ws, ref, val, F(10), A("center", "center"), border=box(hair, rgt, hair, hair), fmt=NUM)

    R = _total_block(ws, s, first_item, r - 1, r)
    sum_r = R["tot"]

    # ---- 안내 문구 + 합계 박스 ----
    g = sum_r + 1
    ws.row_dimensions[g].height = 7.5
    n0 = g + 1
    n1 = n0 + 8
    for i, rr in enumerate(range(n0, n1 + 1)):
        ws.row_dimensions[rr].height = [15, 3, 15, 3, 15, 3.75, 15, 3.75, 15][i]
    put(ws, f"B{n0}:S{n1}", s["terms"], F(7), A("left", "center", True), NOTE_FILL)
    ws[amount_ref] = f"=AC{n0 + 4}"

    box_rows = [("견   적   가", f"=AC{sum_r}", NUM),
                ("부   가   세", f"=AI{sum_r}", NUM),
                ("총        계", f"=AC{n0}+AC{n0+2}", NUM),
                ("작   성   일", s["date"], "yyyy\\-mm\\-dd"),
                ("담        당", s["manager"], "General")]
    for i, (label, val, fmt) in enumerate(box_rows):
        rr = n0 + i * 2
        put(ws, f"U{rr}:AB{rr}", label, F(11), A("left"), border=box(r=thin, b=thin))
        put(ws, f"AC{rr}:AL{rr}", val, F(10 if i != 4 else 9, True),
            A("center" if i < 3 else "right"), border=box(b=thin), fmt=fmt)

    # ---- 별도 비용 ----
    bar = n1 + 2
    ws.row_dimensions[bar - 1].height = 10.5
    ws.row_dimensions[bar].height = 5.25
    put(ws, f"B{bar}:AL{bar}", None, fill=BAR_FILL)
    hr = bar + 1
    ws.row_dimensions[hr].height = 18.75
    put(ws, f"B{hr}:V{hr}", "별도 비용(본 견적 미포함)", F(11, True), A("left", "center", True),
        SUB_FILL, box(r=hair, b=hair))
    for ref in (f"W{hr}:AB{hr}", f"AC{hr}:AH{hr}", f"AI{hr}:AL{hr}"):
        put(ws, ref, None, fill=SUB_FILL, border=box(r=hair, b=hair))
    for i, ex in enumerate(s.get("excluded", [])):
        rr = hr + 1 + i
        ws.row_dimensions[rr].height = 17.25
        put(ws, f"B{rr}:V{rr}", " - " + ex, F(9), A("left", "center", True), border=box(r=hair, t=hair, b=hair))
        for ref in (f"W{rr}:AB{rr}", f"AC{rr}:AH{rr}", f"AI{rr}:AL{rr}"):
            put(ws, ref, None, border=box(r=hair, t=hair, b=hair))

    ws.page_setup.orientation = "portrait"
    ws.page_setup.paperSize = 9
    ws.page_margins = PageMargins(left=0.3, right=0.3, top=0.35, bottom=0.35,
                                  header=0.2, footer=0.2)
    ws.page_setup.fitToWidth = 1          # 인쇄 시 모든 열을 한 페이지 폭에 맞춤
    ws.page_setup.fitToHeight = 1         # 견적서는 1장
    ws.sheet_properties.pageSetUpPr.fitToPage = True
    ws.print_options.horizontalCentered = True
    ws.print_area = f"A1:AL{hr + len(s.get('excluded', []))}"     # AM(빈 열)까지 넣으면 가운데 정렬이 왼쪽으로 밀린다
    return ws, {"sum": R["sub"], "tot": sum_r, "rows": amount_rows}


def place_images(ws, assets, logo=True, seal_at=(33, 16, 4, 7), seal_size=(60, 63)):
    """로고/직인 삽입. logo=False면 직인만 (공급자 정보를 셀 표로 넣은 경우)."""
    def anchor(col, coff_px, row, roff_px, w, h):
        m = AnchorMarker(col=col, colOff=pixels_to_EMU(coff_px), row=row, rowOff=pixels_to_EMU(roff_px))
        return OneCellAnchor(_from=m, ext=XDRPositiveSize2D(pixels_to_EMU(w), pixels_to_EMU(h)))

    logo_p = os.path.join(assets, "bluesoft_logo.jpg")
    seal_p = os.path.join(assets, "bluesoft_seal.png")
    if logo and os.path.exists(logo_p):
        im = XLImage(logo_p); im.width, im.height = 255, 114
        im.anchor = anchor(20, 11, 5, 6, 255, 114)
        ws.add_image(im)
    if os.path.exists(seal_p):
        w, h = seal_size
        im = XLImage(seal_p); im.width, im.height = w, h
        im.anchor = anchor(*seal_at, w, h)
        ws.add_image(im)


# --------------------------------------------------------------------------
# 2) 견적상세내역
# --------------------------------------------------------------------------
def sheet_detail(wb, s):
    ws = wb.create_sheet("견적상세내역")
    ws.sheet_view.showGridLines = False
    for col, w in {"A": 2.5, "B": 20, "C": 46, "D": 6, "E": 6, "F": 12, "G": 14, "H": 9, "I": 20}.items():
        ws.column_dimensions[col].width = w

    put(ws, "B1", "견적 상세내역 (산출 근거)", F(14, True))
    put(ws, "B2", f"{s['project']}   |   {s['quote_no']}   |   {s['date']}", F(9, color="FF595959"))
    put(ws, "B3", "※ 구분별 소계가 자동 합산되어 할인·단수조정을 거쳐 합계가 되고, 그 합계가 견적서의 공급가가 됩니다.",
        F(8, color="FF808080"))
    for i, lab in enumerate(["구분", "세부 항목", "단위", "수량", "단가", "금액", "소요일수", "비고"]):
        c = ws.cell(row=5, column=2 + i, value=lab)
        c.font, c.alignment, c.fill = F(10, True), A("center"), HDR_FILL
        c.border = box(thin, thin, thin, thin)

    r = 6
    sub_rows = []
    for grp in s["detail"]:
        start_r = r
        for it in grp["rows"]:
            vals = [None, it["name"], it.get("unit", "식"), it.get("qty", 1),
                    it.get("price", 0), f"=E{r}*F{r}", it.get("days"), it.get("note")]
            for ci, v in enumerate(vals):
                c = ws.cell(row=r, column=2 + ci, value=v)
                c.font = F(9)
                c.border = box(thin if ci == 0 else hair, thin if ci == 7 else hair, hair, hair)
                c.alignment = A("center") if ci in (2, 3, 6) else (A("right") if ci in (4, 5) else A("left", "center", True))
                if ci in (4, 5): c.number_format = NUM
            ws.row_dimensions[r].height = 18
            r += 1
        end_r = r - 1
        ws.merge_cells(f"B{start_r}:B{end_r}")
        put(ws, f"B{start_r}", grp["group"], F(10, True), A("center", "center", True))
        for ci in range(8):
            c = ws.cell(row=r, column=2 + ci)
            c.font = F(9, True); c.fill = SUB_FILL
            c.border = box(thin if ci == 0 else hair, thin if ci == 7 else hair, hair, thin)
        ws.cell(row=r, column=3, value="소  계").alignment = A("center")
        c = ws.cell(row=r, column=7, value=f"=SUM(G{start_r}:G{end_r})")
        c.number_format, c.alignment = NUM, A("right")
        ws.cell(row=r, column=8, value=f"=SUM(H{start_r}:H{end_r})").alignment = A("center")
        sub_rows.append(r)
        r += 1

    # ---- 소계 → 할인 → 단수조정 → 합계 → 부가세 → 총계 ----
    disc = s.get("discount_rate") or 0
    rnd = s.get("rounding") or 0
    sub = r
    lines = [("소  계 (공급가)", "+".join(f"G{x}" for x in sub_rows))]
    R = {"sub": sub}
    nxt = sub + 1
    if disc:
        R["disc"] = nxt; nxt += 1
        lines.append((s.get("discount_label") or f"할인 ({disc:.0%})", f"-ROUND(G{sub}*{disc},0)"))
    if rnd:
        R["rnd"] = nxt; nxt += 1
        prev = f"+G{R['disc']}" if disc else ""
        lines.append(("단수조정", f"-MOD(G{sub}{prev},{rnd})"))
    R["tot"] = nxt
    lines.append(("합  계 (공급가)", "+".join(f"G{R[k]}" for k in ("sub", "disc", "rnd") if k in R)))
    R["vat"] = nxt + 1
    lines.append(("부가세 (10%)", f"ROUND(G{R['tot']}*0.1,0)"))
    lines.append(("총  계 (VAT 포함)", f"G{R['tot']}+G{R['vat']}"))

    for i, (lab, expr) in enumerate(lines):
        rr = sub + i
        strong = lab.startswith("합") or lab.startswith("총")
        for ci in range(8):
            c = ws.cell(row=rr, column=2 + ci)
            c.border = box(thin if ci == 0 else hair, thin if ci == 7 else hair, hair, thin)
            c.font = F(10, strong)
            if lab.startswith("총"):
                c.fill = HDR_FILL
            elif strong:
                c.fill = SUB_FILL
        ws.cell(row=rr, column=3, value=lab).alignment = A("center")
        c = ws.cell(row=rr, column=7, value="=" + expr)
        c.number_format, c.alignment = NUM, A("right")

    r = R["vat"] + 3
    put(ws, f"B{r}", "※ 산출 기준", F(9, True))
    for i, line in enumerate(s.get("basis", [])):
        put(ws, f"B{r+1+i}", " · " + line, F(8, color="FF595959"))
    R["subs"] = sub_rows
    return ws, R


def detail_checks(ws, dref, merged, detailed):
    """견적서 시트가 생성된 뒤 대조 수식을 채운다."""
    if detailed and len(detailed["rows"]) == len(dref["subs"]):
        for i, rr in enumerate(dref["subs"]):
            c = ws.cell(row=rr, column=9,
                        value=f"=IF(G{rr}='견적서-상세금액본'!W{detailed['rows'][i]},\"견적서 일치\",\"확인 필요\")")
            c.alignment, c.font = A("center"), F(9, True)
    c = ws.cell(row=dref["tot"], column=9,
                value=f'=IF(G{dref["tot"]}=견적서!W{merged["tot"]},"견적서 일치","확인 필요")')
    c.alignment, c.font = A("center"), F(10, True)


# --------------------------------------------------------------------------
# 3) 원가산출_공공  (SW기술자 노임단가 방식)
# --------------------------------------------------------------------------
def sheet_cost_public(wb, s):
    ws = wb.create_sheet("원가산출_공공")
    ws.sheet_view.showGridLines = False
    c = s.get("cost_public", {})
    for col, w in {"A": 2.5, "B": 28, "C": 34, "D": 8, "E": 9, "F": 14, "G": 16, "H": 22}.items():
        ws.column_dimensions[col].width = w

    put(ws, "B1", "원 가 산 출 내 역 서", F(14, True))
    put(ws, "B2", f"{s['project']}   |   {s['quote_no']}   |   {s['date']}", F(9, color="FF595959"))
    put(ws, "B3", "※ SW사업 대가산정 가이드(직접인건비 + 제경비 + 기술료 + 직접경비) 기준", F(8, color="FF808080"))

    # 요율 입력부
    for i, (lab, val, fmt) in enumerate([
            ("제경비율", c.get("overhead_rate", 1.10), "0%"),
            ("기술료율", c.get("tech_fee_rate", 0.20), "0%"),
            ("월 근무일수", c.get("workdays_per_month", 20.9), "0.0")]):
        put(ws, f"G{2+i}", lab, F(9, True), A("right"))
        put(ws, f"H{2+i}", val, F(9, True), A("center"), border=box(b=hair), fmt=fmt)
    put(ws, "G5", "목표 공급가", F(9, True), A("right"))
    put(ws, "G6", "목표 직접인건비", F(9, True, "FF1F4E79"), A("right"))

    def header(r, cols):
        for i, lab in enumerate(cols):
            cc = ws.cell(row=r, column=2 + i, value=lab)
            cc.font, cc.alignment, cc.fill = F(10, True), A("center"), HDR_FILL
            cc.border = box(thin, thin, thin, thin)

    r = 8
    put(ws, f"B{r}", "1. 직접인건비", F(11, True)); r += 1
    header(r, ["등급 / 직무", "산출 근거", "투입인원", "투입 M/M", "월 노임단가", "금액", "비고"]); r += 1
    lab_start = r
    for it in c.get("labor", []):
        vals = [it["grade"], it.get("basis", ""), it.get("persons", 1), it.get("mm", 0),
                it.get("monthly", 0), f"=D{r}*E{r}*F{r}", it.get("note", "")]
        for ci, v in enumerate(vals):
            cc = ws.cell(row=r, column=2 + ci, value=v)
            cc.font = F(9); cc.border = box(hair, hair, hair, hair)
            cc.alignment = A("center") if ci in (2, 3) else (A("right") if ci in (4, 5) else A("left", "center", True))
            if ci in (4, 5): cc.number_format = NUM
            if ci == 3: cc.number_format = "0.00"
        ws.row_dimensions[r].height = 19
        r += 1
    lab_end = r - 1
    lab_sum = r
    for ci in range(7):
        cc = ws.cell(row=r, column=2 + ci); cc.font = F(10, True); cc.fill = SUB_FILL
        cc.border = box(thin, thin, thin, thin)
    ws.cell(row=r, column=2, value="직접인건비 소계").alignment = A("center")
    ws.cell(row=r, column=5, value=f"=SUM(E{lab_start}:E{lab_end})").number_format = "0.00"
    ws.cell(row=r, column=5).alignment = A("center")
    cc = ws.cell(row=r, column=7, value=f"=SUM(G{lab_start}:G{lab_end})")
    cc.number_format, cc.alignment = NUM, A("right")
    r += 2

    put(ws, f"B{r}", "2. 제경비 · 기술료", F(11, True)); r += 1
    header(r, ["구분", "산출 근거", "", "", "요율", "금액", "비고"]); r += 1
    oh, tf = r, r + 1
    for lab, basis, expr, rate_ref in [
            ("제경비", "직접인건비 × 제경비율", f"=ROUND(G{lab_sum}*$H$2,0)", "=$H$2"),
            ("기술료", "(직접인건비+제경비) × 기술료율", f"=ROUND((G{lab_sum}+G{oh})*$H$3,0)", "=$H$3")]:
        for ci in range(7):
            cc = ws.cell(row=r, column=2 + ci); cc.font = F(9); cc.border = box(hair, hair, hair, hair)
        ws.cell(row=r, column=2, value=lab).alignment = A("center")
        ws.cell(row=r, column=3, value=basis).alignment = A("left")
        cc = ws.cell(row=r, column=6, value=rate_ref); cc.number_format = "0%"; cc.alignment = A("center")
        cc = ws.cell(row=r, column=7, value=expr); cc.number_format, cc.alignment = NUM, A("right")
        r += 1
    r += 1

    put(ws, f"B{r}", "3. 직접경비", F(11, True)); r += 1
    header(r, ["항목", "산출 근거", "수량", "단위", "단가", "금액", "비고"]); r += 1
    dir_start = r
    for it in c.get("direct", []):
        vals = [it["name"], it.get("basis", ""), it.get("qty", 1), it.get("unit", "식"),
                it.get("price", 0), f"=D{r}*F{r}", it.get("note", "")]
        for ci, v in enumerate(vals):
            cc = ws.cell(row=r, column=2 + ci, value=v)
            cc.font = F(9); cc.border = box(hair, hair, hair, hair)
            cc.alignment = A("center") if ci in (2, 3) else (A("right") if ci in (4, 5) else A("left", "center", True))
            if ci in (4, 5): cc.number_format = NUM
        r += 1
    dir_end = r - 1
    dir_sum = r
    for ci in range(7):
        cc = ws.cell(row=r, column=2 + ci); cc.font = F(10, True); cc.fill = SUB_FILL
        cc.border = box(thin, thin, thin, thin)
    ws.cell(row=r, column=2, value="직접경비 소계").alignment = A("center")
    cc = ws.cell(row=r, column=7, value=f"=SUM(G{dir_start}:G{dir_end})")
    cc.number_format, cc.alignment = NUM, A("right")
    adj = None
    if c.get("adjust", True):
        r += 1
        put(ws, f"B{r}", "4. 조정", F(11, True)); r += 1
        header(r, ["구분", "산출 근거", "", "", "", "금액", "비고"]); r += 1
        adj = r
        for ci in range(7):
            cc = ws.cell(row=r, column=2 + ci); cc.font = F(9); cc.border = box(hair, hair, hair, hair)
        ws.cell(row=r, column=2, value=c.get("adjust_label", "협의 조정")).alignment = A("center")
        ws.cell(row=r, column=3, value="견적 공급가 − (직접인건비+제경비+기술료+직접경비)").alignment = A("left")
        cc = ws.cell(row=r, column=7,
                     value=f"=견적서!W{s['_quote_sum_row']}-(G{lab_sum}+G{oh}+G{tf}+G{dir_sum})")
        cc.number_format, cc.alignment = NUM, A("right")
        ws.cell(row=r, column=8, value="0에 근접하도록 M/M 조정").font = F(8, color="FF808080")
        r += 1
    r += 2

    tot = r
    base_expr = f"=G{lab_sum}+G{oh}+G{tf}+G{dir_sum}" + (f"+G{adj}" if adj else "")
    for i, (lab, expr) in enumerate([
            ("합  계 (공급가)", base_expr),
            ("부가세 (10%)", f"=ROUND(G{tot}*0.1,0)"),
            ("총  계 (VAT 포함)", f"=G{tot}+G{tot+1}")]):
        rr = tot + i
        for ci in range(7):
            cc = ws.cell(row=rr, column=2 + ci); cc.font = F(11, True)
            cc.border = box(thin, thin, thin, thin)
            if i == 2: cc.fill = HDR_FILL
        ws.cell(row=rr, column=2, value=lab).alignment = A("center")
        cc = ws.cell(row=rr, column=7, value=expr); cc.number_format, cc.alignment = NUM, A("right")
    chk = ws.cell(row=tot, column=8,
                  value='=IF(ABS(G{0}-견적서!W{1})<1,"견적서 일치","확인 필요")'.format(tot, s["_quote_sum_row"]))
    chk.font, chk.alignment = F(9, True), A("center")

    put(ws, "H5", f"=견적서!W{s['_quote_sum_row']}", F(9, True), A("center"),
        border=box(b=hair), fmt=NUM)
    put(ws, "H6", f"=ROUND((H5-G{dir_sum})/((1+H2)*(1+H3)),0)", F(9, True, "FF1F4E79"),
        A("center"), border=box(b=hair), fmt=NUM)
    put(ws, "I6", "← 직접인건비 소계를 이 값에 맞추면 조정액이 0에 수렴", F(8, color="FF808080"), A("left"))

    r = tot + 4
    put(ws, f"B{r}", "※ 산출 기준", F(9, True))
    for i, line in enumerate(c.get("basis", [])):
        put(ws, f"B{r+1+i}", " · " + line, F(8, color="FF595959"))
    return ws


# --------------------------------------------------------------------------
# 4) 원가산출_내부 (실투입 M/D · 마진 검토)
# --------------------------------------------------------------------------
def sheet_cost_internal(wb, s):
    ws = wb.create_sheet("원가산출_내부")
    ws.sheet_view.showGridLines = False
    c = s.get("cost_internal", {})
    for col, w in {"A": 2.5, "B": 18, "C": 14, "D": 10, "E": 13, "F": 15, "G": 10, "H": 26}.items():
        ws.column_dimensions[col].width = w

    put(ws, "B1", "원가 산출 (내부 검토용)", F(14, True))
    put(ws, "B2", f"{s['project']}   |   {s['quote_no']}   |   {s['date']}", F(9, color="FF595959"))
    put(ws, "B3", "※ 대외 제출 금지. 실투입 공수 기준 원가·마진 시뮬레이션 시트입니다.", F(8, True, "FFC00000"))

    def header(r, cols):
        for i, lab in enumerate(cols):
            cc = ws.cell(row=r, column=2 + i, value=lab)
            cc.font, cc.alignment, cc.fill = F(10, True), A("center"), HDR_FILL
            cc.border = box(thin, thin, thin, thin)

    r = 5
    put(ws, f"B{r}", "1. 내부 인건비 (실투입 M/D)", F(11, True)); r += 1
    header(r, ["직군", "담당", "투입 M/D", "일 단가", "원가", "비중", "비고"]); r += 1
    st = r
    for it in c.get("labor", []):
        vals = [it["role"], it.get("owner", ""), it.get("md", 0), it.get("daily", 0),
                f"=D{r}*E{r}", None, it.get("note", "")]
        for ci, v in enumerate(vals):
            cc = ws.cell(row=r, column=2 + ci, value=v)
            cc.font = F(9); cc.border = box(hair, hair, hair, hair)
            cc.alignment = A("center") if ci in (2,) else (A("right") if ci in (3, 4, 5) else A("left"))
            if ci in (3, 4): cc.number_format = NUM
        r += 1
    en = r - 1
    lab_sum = r
    for ci in range(7):
        cc = ws.cell(row=r, column=2 + ci); cc.font = F(10, True); cc.fill = SUB_FILL
        cc.border = box(thin, thin, thin, thin)
    ws.cell(row=r, column=2, value="인건비 소계").alignment = A("center")
    ws.cell(row=r, column=4, value=f"=SUM(D{st}:D{en})").alignment = A("center")
    cc = ws.cell(row=r, column=6, value=f"=SUM(F{st}:F{en})"); cc.number_format, cc.alignment = NUM, A("right")
    for rr in range(st, en + 1):
        cc = ws.cell(row=rr, column=7, value=f"=IFERROR(F{rr}/$F${lab_sum},0)")
        cc.number_format, cc.alignment, cc.font = "0.0%", A("right"), F(9)
    r += 2

    put(ws, f"B{r}", "2. 외주 · 직접경비", F(11, True)); r += 1
    header(r, ["항목", "거래처", "수량", "단가", "원가", "", "비고"]); r += 1
    ost = r
    for it in c.get("outsourcing", []):
        vals = [it["name"], it.get("vendor", ""), it.get("qty", 1), it.get("price", 0),
                f"=D{r}*E{r}", None, it.get("note", "")]
        for ci, v in enumerate(vals):
            cc = ws.cell(row=r, column=2 + ci, value=v)
            cc.font = F(9); cc.border = box(hair, hair, hair, hair)
            cc.alignment = A("center") if ci == 2 else (A("right") if ci in (3, 4) else A("left"))
            if ci in (3, 4): cc.number_format = NUM
        r += 1
    oen = r - 1
    out_sum = r
    for ci in range(7):
        cc = ws.cell(row=r, column=2 + ci); cc.font = F(10, True); cc.fill = SUB_FILL
        cc.border = box(thin, thin, thin, thin)
    ws.cell(row=r, column=2, value="외주·경비 소계").alignment = A("center")
    cc = ws.cell(row=r, column=6, value=f"=SUM(F{ost}:F{oen})"); cc.number_format, cc.alignment = NUM, A("right")
    r += 2

    put(ws, f"B{r}", "3. 손익 요약", F(11, True)); r += 1
    head_r = r
    header(r, ["구분", "", "", "", "금액", "비율", "비고"]); r += 1
    base = r
    lines = [("견적 공급가", "=견적서!W{0}".format(s["_quote_sum_row"]), None, ""),
             ("총 원가", f"=F{lab_sum}+F{out_sum}", None, "인건비 + 외주·경비"),
             ("매출총이익", f"=F{base}-F{base+1}", None, ""),
             ("이익률", f"=IFERROR(F{base+2}/F{base},0)", "0.0%", "목표 대비 확인"),
             ("목표 이익률", c.get("target_margin", 0.35), "0.0%", "회사 기준"),
             ("목표 대비", f"=G{base+3}-G{base+4}", "0.0%", "음수면 재검토")]
    for i, (lab, val, fmt, note) in enumerate(lines):
        rr = base + i
        for ci in range(7):
            cc = ws.cell(row=rr, column=2 + ci); cc.font = F(10, i in (2, 3))
            cc.border = box(thin, thin, hair, hair)
            if i in (2, 3): cc.fill = SUB_FILL
        ws.cell(row=rr, column=2, value=lab).alignment = A("center")
        col = 7 if fmt else 6                      # 비율 항목은 [비율] 열에
        cc = ws.cell(row=rr, column=col, value=val)
        cc.number_format, cc.alignment = (fmt or NUM), A("right")
        cc.font = F(10, i in (2, 3))
        ws.cell(row=rr, column=8, value=note).font = F(8, color="FF808080")
    r = base + len(lines) + 2

    put(ws, f"B{r}", "※ 검토 포인트", F(9, True))
    for i, line in enumerate(c.get("notes", [])):
        put(ws, f"B{r+1+i}", " · " + line, F(8, color="FF595959"))
    return ws


# --------------------------------------------------------------------------
# 5) 단가표 (프로젝트 유형별 프리셋)
# --------------------------------------------------------------------------
def sheet_rates(wb, rates):
    ws = wb.create_sheet("단가표")
    ws.sheet_view.showGridLines = False
    for col, w in {"A": 2.5, "B": 26, "C": 46, "D": 8, "E": 14, "F": 40}.items():
        ws.column_dimensions[col].width = w
    put(ws, "B1", "표준 단가표 (프로젝트 유형별 프리셋)", F(14, True))
    put(ws, "B2", "※ 사내 기준 단가입니다. 프로젝트 난이도·고객사·경쟁 상황에 따라 ±20% 범위에서 조정하세요.",
        F(8, color="FF808080"))
    r = 4
    for preset in rates:
        put(ws, f"B{r}", preset["name"], F(12, True, "FF1F4E79"))
        if preset.get("note"):
            put(ws, f"C{r}", preset["note"], F(8, color="FF808080"))
        r += 1
        for i, lab in enumerate(["구분", "항목", "단위", "단가", "산정 기준 / 비고"]):
            cc = ws.cell(row=r, column=2 + i, value=lab)
            cc.font, cc.alignment, cc.fill = F(10, True), A("center"), HDR_FILL
            cc.border = box(thin, thin, thin, thin)
        r += 1
        for grp in preset["groups"]:
            st = r
            for it in grp["rows"]:
                vals = [None, it[0], it[1], it[2], it[3] if len(it) > 3 else ""]
                for ci, v in enumerate(vals):
                    cc = ws.cell(row=r, column=2 + ci, value=v)
                    cc.font = F(9); cc.border = box(hair, hair, hair, hair)
                    cc.alignment = A("center") if ci == 2 else (A("right") if ci == 3 else A("left", "center", True))
                    if ci == 3: cc.number_format = NUM
                r += 1
            ws.merge_cells(f"B{st}:B{r-1}")
            put(ws, f"B{st}", grp["group"], F(9, True), A("center", "center", True))
        r += 2
    return ws


def landscape_fit(ws, pages_tall=0):
    ws.page_setup.orientation = "landscape"
    ws.page_setup.paperSize = 9
    ws.page_setup.fitToWidth = 1
    ws.page_setup.fitToHeight = pages_tall
    ws.sheet_properties.pageSetUpPr.fitToPage = True
    ws.print_options.horizontalCentered = True


def build(spec, out, assets="./assets"):
    global FONT
    FONT = spec.get("font", FONT)
    if not spec.get("quote_no"):
        spec["quote_no"] = next_quote_no(spec["date"], spec.get("archive_dir"),
                                         spec.get("used_quote_nos", []))
    wb = Workbook()
    wb.remove(wb.active)

    # 1) 상세내역을 먼저 만든다 — 견적서의 금액이 이 시트를 참조하기 때문
    dref = None
    if spec.get("detail"):
        ws_d, dref = sheet_detail(wb, spec)
        landscape_fit(ws_d)

    # 2) 견적서 2종
    has_sup = spec.get("supplier") is not None
    # 직인 : 공급자 표를 쓰면 대표자 행에 겹쳐 찍고, 아니면 로고 카드 위에
    seal = (29, 10, SUP_TOP, 18) if has_sup else (33, 16, 4, 7)
    size = (34, 36) if has_sup else (60, 63)
    xref = None
    if spec.get("detail_sheet"):          # 견적서-상세금액본 : 기본 생성 안 함
        ws_x, xref = sheet_quote(wb, spec, dref, mode="detail")
        place_images(ws_x, assets, logo=not has_sup, seal_at=seal, seal_size=size)
    ws_m, mref = sheet_quote(wb, spec, dref, mode="merged")
    place_images(ws_m, assets, logo=not has_sup, seal_at=seal, seal_size=size)

    if dref:
        detail_checks(ws_d, dref, mref, xref)

    spec["_quote_sum_row"] = mref["tot"]        # 원가산출 시트가 참조하는 공급가 행
    spec["_quote_total_row"] = mref["tot"] + 6

    if spec.get("cost_public"):
        landscape_fit(sheet_cost_public(wb, spec), 1)
    if spec.get("cost_internal") and spec.get("internal_sheet"):   # 내부 검토용 : 기본 생성 안 함
        landscape_fit(sheet_cost_internal(wb, spec), 1)
    if spec.get("rates"):
        landscape_fit(sheet_rates(wb, spec["rates"]))

    # 3) 시트 순서 : 견적서 → 견적서-상세금액본 → 견적상세내역 → 원가... → 단가표
    order = ["견적서", "견적서-상세금액본", "견적상세내역",
             "원가산출_공공", "원가산출_내부", "단가표"]
    wb._sheets.sort(key=lambda w: order.index(w.title) if w.title in order else 99)
    wb.active = 0

    author = spec.get("author", "블루소프트 김태주 책임")
    wb.properties.creator = author
    wb.properties.lastModifiedBy = author
    wb.properties.title = spec.get("project", "")
    wb.properties.company = "(주)블루소프트"
    wb.save(out)
    return out


DEFAULT_TERMS = ("  ■ 이 견적서는 작성일로부터 30일간 유효합니다.\n\n"
                 "  ■ 이 견적서는 계약서를 별도로 작성하지 않는 한 계약서와 동일한 \n"
                 "      효력을 지닙니다(단, 서명 날인이 없는 것은 무효로 합니다).\n\n"
                 "  ■ 내용 변경으로 인한 가격상승은 제작의뢰시에 추가로 부담합니다.\n\n"
                 "  ■ 기타 자세한 문의는 blue@bluesoft.co.kr로 문의바랍니다.")

if __name__ == "__main__":
    ap = argparse.ArgumentParser()
    ap.add_argument("spec")
    ap.add_argument("-o", "--out", default=None)
    ap.add_argument("--archive", default=None,
                    help="기존 견적서 폴더. 파일명에서 YYMM-NNN 을 읽어 다음 순번을 채번한다")
    ap.add_argument("--assets", default=os.path.join(os.path.dirname(os.path.abspath(__file__)), "assets"))
    a = ap.parse_args()
    spec = json.load(open(a.spec, encoding="utf-8"))
    spec.setdefault("terms", DEFAULT_TERMS)
    if a.archive:
        spec["archive_dir"] = a.archive
    # 파일명 규칙 : YYYYMMDD_순번_고객사_사업명_견적서.xlsx
    slug = spec.get("file_slug") or re.sub(r"[^0-9A-Za-z가-힣]", "", spec["project"].replace("의 건", ""))
    cli = re.sub(r"\(주\)|주식회사|\s", "", spec["client"])
    seq = spec.get("quote_no", "").split("-")[-1] or "001"
    out = a.out or f"{spec['date'].replace('-','')}_{seq}_{cli}_{slug}_견적서.xlsx"
    print(build(spec, out, a.assets))
