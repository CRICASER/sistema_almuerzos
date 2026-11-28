/**
 * SkeletonLoader: primitivas de carga con la estetica institucional SENA.
 *
 * Reglas de diseno (alineadas con login.php y assets/css/estilos.css):
 * - Tarjetas blancas con borde sutil #CBD5E1, radio rounded-xl y shadow-sm.
 * - Bloques de carga neutros: bg-slate-200 animate-pulse rounded-lg.
 * - Tipografia sans-serif institucional (heredada del body en index.css).
 *
 * Objetivo WPO/CLS: cada skeleton replica las dimensiones reales del bloque
 * que sustituye. Las alturas se mantienen medidas sobre los componentes
 * reales (App.tsx y AprendizPanel.tsx) para que el intercambio no mueva el
 * layout:
 *
 *   - Encabezado de App .......... min-h-[80px] en escritorio y cuando la
 *     navegacion se envuelve a dos filas, que es lo que pasa en celular.
 *   - Tarjeta de AprendizPanel ... min-h-[200px] = 144 px de contenido
 *     (32 + 16 + 24 + 16 + 56) + 48 px de p-6 + 2 px de bordes.
 *
 * Nota de implementacion: SkeletonBloque fija su propio fondo y radio; el
 * className de cada llamada solo aporta tamano y margenes, de modo que no
 * se depende del orden en que Tailwind emita dos utilidades del mismo tipo.
 */

type BloqueProps = {
  /** Clases de Tailwind con el tamano y los margenes del bloque (ej. "h-12 w-32"). */
  className: string;
};

/**
 * Bloque base: caja animada gris claro con radio suave.
 * Se marca aria-hidden porque el estado de carga se anuncia una sola vez
 * desde el contenedor con role="status".
 */
export function SkeletonBloque({ className }: BloqueProps) {
  return (
    <div aria-hidden="true" className={`animate-pulse rounded-lg bg-slate-200 ${className}`.trim()} />
  );
}

/**
 * Texto solo para lectores de pantalla: anuncia la carga una sola vez.
 */
export function SkeletonAnuncio({ texto = 'Cargando información...' }: { texto?: string }) {
  return (
    <span role="status" aria-live="polite" className="sr-only">
      {texto}
    </span>
  );
}

/**
 * Encabezado de la app (usuario + rol + navegacion).
 *
 * Reproduce el armazon del encabezado real: tarjeta blanca con borde
 * #CBD5E1, avatar de 40 px (h-10), dos lineas de texto y dos botones de
 * 40 px. El min-h-[80px] garantiza la misma altura final.
 */
export function SkeletonEncabezadoApp() {
  return (
    <div
      aria-hidden="true"
      className="flex min-h-[80px] flex-wrap items-center justify-between gap-3 rounded-xl border border-[#CBD5E1] bg-white px-5 py-4 shadow-sm"
    >
      <div className="flex items-center gap-3">
        <SkeletonBloque className="h-10 w-10" />
        <div className="flex flex-col gap-2">
          <SkeletonBloque className="h-[18px] w-36" />
          <SkeletonBloque className="h-[15px] w-24" />
        </div>
      </div>

      <div className="flex flex-wrap gap-2">
        <SkeletonBloque className="h-10 w-28" />
        <SkeletonBloque className="h-10 w-24" />
      </div>
    </div>
  );
}

/**
 * Panel de aprendiz: tarjeta blanca con titulo, texto y boton.
 *
 * min-h-[200px] es la altura real medida de la tarjeta en AprendizPanel:
 *   titulo text-2xl (32 px) + mb-4 (16) + parrafo (24) + mb-4 (16)
 *   + boton (56) = 144 px de contenido + p-6 (48) + bordes (2) = 194 px,
 *   redondeado a 200 px por el min-h.
 */
export function SkeletonPanelAprendiz() {
  return (
    <section aria-hidden="true" className="mx-auto max-w-2xl p-6">
      <div className="min-h-[200px] rounded-xl border border-[#CBD5E1] bg-white p-6 shadow-sm">
        <SkeletonBloque className="mb-4 h-8 w-64" />
        <SkeletonBloque className="mb-4 h-6 w-full" />
        <SkeletonBloque className="h-14 w-56" />
      </div>
    </section>
  );
}

/**
 * Esqueleto completo de la primera carga de la app.
 *
 * Usa el mismo contenedor que la vista autenticada
 * (min-h-screen bg-[#F8FAFC] py-10 + header max-w-3xl + panel max-w-2xl),
 * de modo que al resolverse la sesion solo se sustituye el contenido de los
 * bloques y no el armazon de la pagina.
 */
export function SkeletonApp() {
  return (
    <main className="min-h-screen bg-[#F8FAFC] py-10">
      <SkeletonAnuncio texto="Verificando sesión..." />
      <header className="mx-auto mb-8 max-w-3xl px-6">
        <SkeletonEncabezadoApp />
      </header>
      <SkeletonPanelAprendiz />
    </main>
  );
}

export default SkeletonBloque;
