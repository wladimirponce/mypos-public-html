"""
Herramientas de compras — solo lectura.
Endpoints:
  GET /v1/compras?estado=PENDIENTE&empresa_id=X       → OC sin confirmar
  GET /v1/compras-inteligentes/sugerencias?empresa_id=X → reposición automática
  GET /v1/proveedores/comparacion-precios?empresa_id=X  → qué proveedor vende más barato
"""

from __future__ import annotations

from typing import Optional

from langchain_core.tools import tool

from tools.mypos_client import web_get


@tool
async def compras_pendientes(
    empresa_id: int,
    sucursal_id: Optional[int] = None,
    limite: int = 10,
) -> str:
    """
    Lista las órdenes de compra pendientes de confirmar o en borrador.
    Útil para saber qué compras están esperando aprobación o recepción.

    Args:
        empresa_id: ID de la empresa del operador autenticado.
        sucursal_id: Filtrar por sucursal (opcional).
        limite: Máximo de resultados (default 10).
    """
    params: dict = {"per_page": max(1, min(limite, 50)), "page": 1}
    if sucursal_id:
        params["sucursal_id"] = sucursal_id

    pendientes_total: list[dict] = []
    for estado in ("PENDIENTE", "BORRADOR"):
        try:
            data = await web_get("/v1/compras", empresa_id, {**params, "estado": estado})
        except Exception:
            continue
        if not data.get("success"):
            continue
        payload = data.get("data") or {}
        items = payload.get("compras") or (payload if isinstance(payload, list) else [])
        pendientes_total.extend(items)

    if not pendientes_total:
        return "No hay órdenes de compra pendientes ni en borrador."

    pendientes_total = pendientes_total[: max(1, min(limite, 50))]
    lines = [f"Órdenes de compra pendientes ({len(pendientes_total)}):"]
    for c in pendientes_total:
        proveedor = c.get("proveedor_nombre") or c.get("proveedor") or "Sin proveedor"
        estado = c.get("estado") or "?"
        total = float(c.get("total") or 0)
        fecha = c.get("fecha_documento") or c.get("fecha_ingreso") or ""
        folio = c.get("folio") or c.get("id") or "?"
        lines.append(
            f"  [{estado}] #{folio} · {proveedor}"
            f" · ${total:,.0f}"
            + (f" · {fecha}" if fecha else "")
        )
    return "\n".join(lines)


@tool
async def sugerencias_reposicion(
    empresa_id: int,
    sucursal_id: Optional[int] = None,
    dias_consumo: int = 60,
) -> str:
    """
    Genera sugerencias automáticas de reposición basadas en el historial de consumo.
    Identifica qué productos conviene comprar, en qué cantidad y a qué proveedor.

    Args:
        empresa_id: ID de la empresa del operador autenticado.
        sucursal_id: Filtrar por ubicación/sucursal (opcional).
        dias_consumo: Período de historial para calcular consumo promedio (default 60 días).
    """
    params: dict = {"dias_consumo": dias_consumo}
    if sucursal_id:
        params["ubicacion_id"] = sucursal_id

    try:
        data = await web_get("/v1/compras-inteligentes/sugerencias", empresa_id, params)
    except Exception as exc:
        return f"Error al obtener sugerencias: {exc}"

    if not data.get("success"):
        return f"Sin sugerencias: {data.get('message', 'sin detalle')}"

    payload = data.get("data") or {}
    sugerencias = payload.get("sugerencias") or []
    por_proveedor = payload.get("agrupado_por_proveedor") or []

    if not sugerencias:
        return "No hay productos que requieran reposición en este momento."

    lines = [
        f"Sugerencias de reposición ({len(sugerencias)} productos, "
        f"basado en {dias_consumo} días de consumo):"
    ]

    if por_proveedor:
        for grupo in por_proveedor[:5]:
            proveedor = grupo.get("proveedor_nombre") or "Sin proveedor"
            items = grupo.get("items") or []
            total_items = len(items)
            lines.append(f"\n  Proveedor: {proveedor} ({total_items} productos)")
            for s in items[:4]:
                nombre = s.get("producto_nombre") or s.get("nombre") or "?"
                qty = float(s.get("cantidad_sugerida") or s.get("cantidad") or 0)
                explicacion = s.get("explicacion") or ""
                lines.append(f"    · {nombre}: reponer {qty:g} uds" + (f". {explicacion}" if explicacion else ""))
            if total_items > 4:
                lines.append(f"    … y {total_items - 4} más de este proveedor")
    else:
        for s in sugerencias[:10]:
            nombre = s.get("producto_nombre") or s.get("nombre") or "?"
            qty = float(s.get("cantidad_sugerida") or s.get("cantidad") or 0)
            lines.append(f"  · {nombre}: reponer {qty:g} uds")
        if len(sugerencias) > 10:
            lines.append(f"  … y {len(sugerencias) - 10} más.")

    return "\n".join(lines)


def _clp(valor) -> str:
    return f"${int(valor or 0):,.0f}".replace(",", ".")


def _fecha_corta(fecha: str) -> str:
    partes = (fecha or "")[:10].split("-")
    return f"{partes[2]}-{partes[1]}" if len(partes) == 3 else fecha


@tool
async def mejores_precios_proveedores(
    empresa_id: int,
    producto: str = "",
    limite: int = 8,
) -> str:
    """
    Compara el último precio de compra de cada proveedor: qué proveedor vende más
    barato cada producto y cuánto se ahorra por unidad. Sin `producto`, muestra los
    productos con mayor diferencia entre proveedores y qué proveedor conviene más.

    Args:
        empresa_id: ID de la empresa del operador autenticado.
        producto: nombre, código o código de barra para comparar un producto (opcional).
        limite: máximo de productos a listar (default 8).
    """
    limite = max(1, min(limite, 20))
    params: dict = {"limite": limite}
    if producto.strip():
        params["buscar"] = producto.strip()

    try:
        data = await web_get("/v1/proveedores/comparacion-precios", empresa_id, params)
    except Exception as exc:
        return f"No pude comparar precios de proveedores: {exc}"
    if not data.get("success"):
        return data.get("message") or "No pude comparar precios de proveedores."

    payload = data.get("data") or {}
    productos = payload.get("productos") or []
    un_proveedor = payload.get("productos_un_proveedor") or []
    lines: list[str] = []

    if productos:
        if producto.strip():
            lines.append(f"Precios de compra por proveedor para \"{producto.strip()}\" (último precio de cada uno):")
        else:
            total = int(payload.get("total_comparados") or len(productos))
            lines.append(f"Comparé {total} producto(s) que compras a dos o más proveedores (último precio de cada uno).")
            resumen = payload.get("proveedores") or []
            if resumen and int(resumen[0].get("productos_mas_barato") or 0) > 0:
                top = resumen[0]
                lines.append(
                    f"El más conveniente es {top.get('proveedor_nombre')}: más barato en "
                    f"{top.get('productos_mas_barato')} de {top.get('productos_comparados')} productos comparados."
                )
            lines.append("Donde más ahorras eligiendo proveedor:")
        for p in productos:
            precios = " · ".join(
                f"{x.get('proveedor_nombre')} {_clp(x.get('precio_unitario'))} ({_fecha_corta(str(x.get('fecha_precio') or ''))})"
                for x in (p.get("proveedores") or [])[:4]
            )
            mejor = (p.get("mejor") or {}).get("proveedor_nombre") or "?"
            lines.append(
                f"  • {p.get('producto_nombre')}: conviene {mejor}, ahorras {_clp(p.get('diferencia'))} por unidad "
                f"({str(p.get('diferencia_pct')).replace('.', ',')}%). {precios}"
            )

    if un_proveedor and (producto.strip() or not productos):
        lines.append("Con precio de un solo proveedor (no hay con qué comparar):")
        for x in un_proveedor[:limite]:
            lines.append(f"  • {x.get('producto_nombre')}: {x.get('proveedor_nombre')} {_clp(x.get('precio_unitario'))}")
    elif un_proveedor:
        lines.append(f"Otros {payload.get('total_un_proveedor')} producto(s) tienen precio de un solo proveedor.")

    if not un_proveedor:
        lines.extend(str(m) for m in payload.get("mensajes") or [])
    if productos or un_proveedor:
        lines.append("Los precios se guardan solos al confirmar compras con proveedor. Detalle en Proveedores.")
    return "\n".join(lines)
