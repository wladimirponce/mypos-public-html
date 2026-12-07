"""Herramientas deterministas de analitica MyPOS; todas son de solo lectura."""

from __future__ import annotations

from langchain_core.tools import tool
from tools.mypos_client import web_get


@tool
async def calidad_datos(empresa_id: int) -> str:
    """Indica si los datos permiten recomendaciones confiables."""
    data = await web_get("/v1/analytics/calidad-datos", empresa_id)
    payload = data.get("data") or {}
    if not data.get("success"):
        return data.get("message", "No fue posible evaluar la calidad de datos.")
    problemas = [p for p in payload.get("problemas", []) if int(p.get("cantidad") or 0) > 0]
    lines = [f"Preparacion analitica: {payload.get('puntaje', 0)}% ({payload.get('nivel', '?')})."]
    lines.extend(f"- {p.get('titulo')}: {p.get('cantidad')}. {p.get('impacto')}" for p in problemas[:8])
    if not problemas:
        lines.append("No se detectaron brechas en las validaciones actuales.")
    return "\n".join(lines)


@tool
async def analitica_negocio(empresa_id: int) -> str:
    """Resume rotacion, margen, inventario, sucursales y proveedores."""
    data = await web_get("/v1/analytics/resumen", empresa_id)
    payload = data.get("data") or {}
    if not data.get("success"):
        return data.get("message", "No fue posible consultar la analitica.")
    r = payload.get("resumen") or {}
    lines = [f"Ultimos 30 dias: {int(r.get('ventas') or 0)} ventas por ${int(r.get('total') or 0):,.0f}; margen ${int(r.get('margen') or 0):,.0f}."]
    for p in (payload.get("productos") or [])[:5]:
        dias = p.get("dias_inventario")
        lines.append(f"- {p.get('nombre')}: {float(p.get('unidades_vendidas') or 0):g} unidades; cobertura {dias if dias is not None else 'sin rotacion'} dias.")
    return "\n".join(lines)


@tool
async def capital_inmovilizado(empresa_id: int, dias: int = 90) -> str:
    """Consulta capital en inventario y productos sin movimiento."""
    data = await web_get("/v1/reportes/salud-financiera", empresa_id, {"dias": max(30, min(dias, 365))})
    payload = data.get("data") or {}
    if not data.get("success"):
        return data.get("message", "No fue posible consultar la salud financiera.")
    lines = list(payload.get("mensajes") or [])
    lines.extend(f"- {p.get('nombre')}: ${int(p.get('valor') or 0):,.0f} inmovilizados." for p in (payload.get("stock_muerto") or [])[:5])
    return "\n".join(lines)


def clp(valor) -> str:
    monto = int(valor or 0)
    texto = f"${abs(monto):,.0f}".replace(",", ".")
    return f"-{texto}" if monto < 0 else texto


def _params_periodo(mes: str, fecha_desde: str, fecha_hasta: str, sucursal_id: int | None) -> dict:
    """`mes` (YYYY-MM) o rango de fechas; sin nada, el mes en curso."""
    if fecha_desde and fecha_hasta:
        params: dict = {"fecha_desde": fecha_desde, "fecha_hasta": fecha_hasta}
    else:
        if not mes:
            from cl_time import today
            mes = today().strftime("%Y-%m")
        params = {"mes": mes}
    if sucursal_id:
        params["sucursal_id"] = sucursal_id
    return params


@tool
async def utilidad_periodo(
    empresa_id: int,
    mes: str = "",
    fecha_desde: str = "",
    fecha_hasta: str = "",
    sucursal_id: int | None = None,
) -> str:
    """Utilidad del negocio: ventas netas, costo de lo vendido, utilidad bruta, mermas, gastos y utilidad neta.

    Usa `mes` (YYYY-MM) para un mes completo, o `fecha_desde`/`fecha_hasta` (YYYY-MM-DD).
    Sin fechas, informa el mes en curso.
    """
    params = _params_periodo(mes, fecha_desde, fecha_hasta, sucursal_id)

    data = await web_get("/v1/reportes/utilidad", empresa_id, params)
    payload = data.get("data") or {}
    if not data.get("success"):
        return data.get("message", "No fue posible calcular la utilidad.")

    lines = [f"Utilidad del {payload.get('fecha_desde')} al {payload.get('fecha_hasta')}:"]
    lines.extend(payload.get("mensajes") or [])
    lines.append(
        f"- Ventas netas {clp(payload.get('ventas_netas'))} · costo {clp(payload.get('costo_vendido'))}"
        f" · utilidad bruta {clp(payload.get('utilidad_bruta'))}"
        + (f" ({payload['margen_bruto_pct']}%)" if payload.get("margen_bruto_pct") is not None else "")
    )
    lines.append(
        f"- Mermas {clp(payload.get('mermas'))} · gastos {clp(payload.get('gastos'))}"
        f" · utilidad neta {clp(payload.get('utilidad_neta'))}"
    )
    anterior = payload.get("periodo_anterior") or {}
    if anterior:
        lines.append(f"- Período anterior: utilidad neta {clp(anterior.get('utilidad_neta'))}.")
    if payload.get("advertencia"):
        lines.append(str(payload["advertencia"]))
    lines.append("Detalle completo en Informes → Utilidad del mes.")
    return "\n".join(lines)


@tool
async def rentabilidad_productos(
    empresa_id: int,
    mes: str = "",
    fecha_desde: str = "",
    fecha_hasta: str = "",
    sucursal_id: int | None = None,
    top: int = 10,
) -> str:
    """Qué productos dejan más ganancia (en pesos, sin impuestos) y cuáles se venden bajo costo o con poco margen.

    Usa `mes` (YYYY-MM) para un mes completo, o `fecha_desde`/`fecha_hasta` (YYYY-MM-DD).
    Sin fechas, informa el mes en curso.
    """
    params = _params_periodo(mes, fecha_desde, fecha_hasta, sucursal_id)
    params["limit"] = max(1, min(int(top or 10), 50))

    data = await web_get("/v1/reportes/utilidad/productos", empresa_id, params)
    payload = data.get("data") or {}
    if not data.get("success"):
        return data.get("message", "No fue posible calcular la ganancia por producto.")

    lines = [f"Ganancia por producto del {payload.get('fecha_desde')} al {payload.get('fecha_hasta')}:"]
    for i, p in enumerate(payload.get("mas_rentables") or [], start=1):
        margen = f" ({p['margen_pct']}%)" if p.get("margen_pct") is not None else ""
        lines.append(f"{i}. {p.get('nombre')}: {clp(p.get('utilidad'))}{margen}")
    # El primer mensaje repite la lista de arriba; el resto (participación, bajo costo,
    # margen bajo, costos estimados) agrega información.
    lines.extend(m for m in (payload.get("mensajes") or []) if not str(m).startswith("Los productos que más ganancia"))
    lines.append("Detalle completo en Informes → Utilidad del mes.")
    return "\n".join(lines)


@tool
async def retiro_disponible(
    empresa_id: int,
    mes: str = "",
    sucursal_id: int | None = None,
) -> str:
    """Cuánto puede retirar el dueño este mes sin descapitalizar el negocio.

    Parte de la utilidad neta y descuenta el PPM, el fiado sin cobrar y lo ya retirado;
    informa aparte el IVA que hay que guardar. `mes` (YYYY-MM); sin mes, el mes en curso.
    """
    params = _params_periodo(mes, "", "", sucursal_id)
    data = await web_get("/v1/reportes/utilidad/retiro", empresa_id, params)
    payload = data.get("data") or {}
    if not data.get("success"):
        return data.get("message", "No fue posible calcular cuánto puedes retirar.")

    lines = [f"Retiro del mes {payload.get('mes')}: disponible {clp(payload.get('disponible'))}."]
    lines.extend(str(m) for m in payload.get("mensajes") or [])
    lines.append("Detalle en Informes → Utilidad del mes.")
    return "\n".join(lines)
