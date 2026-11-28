import type { ReactNode } from 'react';
import { RotateCcw, ShieldAlert } from 'lucide-react';

/**
 * SkeletonBrutalista: primitivas de carga con la estetica brutalista SENA.
 *
 * Reglas de diseno (no negociables):
 * - Bloques con borde negro grueso (border-4 border-black).
 * - Fondo amarillo institucional #FFFF00 o blanco/negro de alto contraste.
 * - Sombra dura sin difuminado: shadow-[4px_4px_0px_0px_#000000].
 * - Animacion animate-pulse de Tailwind, que ya se neutraliza sola bajo
 *   prefers-reduced-motion.
 *
 * Objetivo WPO/CLS: cada skeleton replica las dimensiones reales del bloque
 * que sustituye. Las alturas se midieron sobre los componentes actuales
 * (App.tsx y AprendizPanel.tsx) para que el intercambio no mueva el layout:
 *
 *   - Encabezado de App .......... 80 px en escritorio y 140 px cuando la
 *     navegacion se envuelve a dos filas, que es lo que pasa en celular.
 *   - Tarjeta de AprendizPanel ... 200 px = 144 px de contenido
 *     (32 + 16 + 24 + 16 + 56) + 48 px de p-6 + 8 px de bordes.
 *
 * Nota de implementacion: el fondo de cada bloque se pasa siempre explicito.
 * Tailwind no garantiza el orden de dos utilidades del mismo tipo cuando se
 * concatenan clases, asi que no se depende de que una sobrescriba a otra.
 */

type BloqueProps = {
  /** Clases de Tailwind con tamano y color del bloque (ej. "h-12 w-32 bg-white"). */
  className: string;
};

/**
 * Bloque base: caja animada con borde negro grueso.
 * Se marca aria-hidden porque el estado de carga se anuncia una sola vez
 * desde el contenedor con role="status".
 */
export function SkeletonBloque({ className }: BloqueProps) {
  return (
    <div aria-hidden="true" className={`animate-pulse border-4 border-black ${className}`.trim()} />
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
 * Reproduce EXACTAMENTE las clases de layout del encabezado real
 * (px-4 py-3, flex-wrap, gap-3) y usa placeholders de la misma altura que
 * los elementos verdaderos: avatar de 20 px, dos lineas de texto con
 * leading-tight y botones de 48 px (h-12 ya incluye los 4 px de borde
 * porque Tailwind usa box-sizing: border-box). Asi el bloque conserva el
 * mismo alto -y el mismo punto de envoltura- cuando llegan los datos.
 */
export function SkeletonEncabezadoApp() {
  return (
    <div
      aria-hidden="true"
      className="border-4 border-black bg-[#FFFF00] shadow-[4px_4px_0px_0px_#000000] px-4 py-3 font-mono flex flex-wrap items-center justify-between gap-3 min-h-[80px]"
    >
      <div className="flex items-center gap-3">
        <SkeletonBloque className="h-5 w-5 bg-white" />
        <div className="flex flex-col gap-1">
          <SkeletonBloque className="h-[18px] w-36 bg-black" />
          <SkeletonBloque className="h-[15px] w-24 bg-black" />
        </div>
      </div>

      <div className="flex flex-wrap gap-3">
        <SkeletonBloque className="h-12 w-32 bg-white" />
        <SkeletonBloque className="h-12 w-28 bg-white" />
      </div>
    </div>
  );
}

/**
 * Panel de aprendiz: tarjeta amarilla con titulo, texto y boton.
 *
 * min-h-[200px] es la altura real medida de la tarjeta en AprendizPanel:
 *   titulo text-2xl (32 px) + mb-4 (16) + parrafo text-base (24) + mb-4 (16)
 *   + boton px-4 py-3 (56) = 144 px de contenido
 *   + p-6 (48) + border-4 superior e inferior (8) = 200 px.
 */
export function SkeletonPanelAprendiz() {
  return (
    <section aria-hidden="true" className="p-6 max-w-2xl mx-auto">
      <div className="bg-[#FFFF00] border-4 border-black shadow-[4px_4px_0px_0px_#000000] p-6 font-mono min-h-[200px]">
        <SkeletonBloque className="h-8 w-64 mb-4 bg-black" />
        <SkeletonBloque className="h-6 w-full mb-4 bg-white" />
        <SkeletonBloque className="h-14 w-56 bg-black" />
      </div>
    </section>
  );
}

/**
 * Esqueleto completo de la primera carga de la app.
 *
 * Usa el mismo contenedor que la vista autenticada
 * (min-h-screen bg-neutral-100 py-10 + header max-w-3xl + panel max-w-2xl),
 * de modo que al resolverse la sesion solo se sustituye el contenido de los
 * bloques y no el armazon de la pagina.
 */
export function SkeletonApp() {
  return (
    <main className="min-h-screen bg-neutral-100 py-10">
      <SkeletonAnuncio texto="Verificando sesión..." />
      <header className="mx-auto mb-8 max-w-3xl px-6">
        <SkeletonEncabezadoApp />
      </header>
      <SkeletonPanelAprendiz />
    </main>
  );
}

type TarjetaErrorProps = {
  /** Titulo corto en mayusculas (por defecto "Error de conexión"). */
  titulo?: string;
  /** Detalle accionable que se muestra bajo el titulo. */
  mensaje: string;
  /** Accion del boton Reintentar: normalmente el refetch() de React Query. */
  onReintentar: () => void;
  /** Deshabilita el boton mientras corre el reintento. */
  reintentando?: boolean;
  /** Acciones extra (por ejemplo, un enlace al inicio de sesion). */
  extra?: ReactNode;
};

/**
 * Tarjeta de error brutalista: borde rojo grueso, cabecera roja y boton
 * Reintentar conectado al refetch de la consulta que fallo.
 *
 * Sustituye al skeleton cuando la peticion falla, asi que hereda el mismo
 * ancho (max-w-2xl) y el mismo ritmo vertical para no provocar saltos.
 */
export function TarjetaErrorBrutalista({
  titulo = 'Error de conexión',
  mensaje,
  onReintentar,
  reintentando = false,
  extra,
}: TarjetaErrorProps) {
  return (
    <section
      role="alert"
      aria-live="assertive"
      className="border-4 border-red-600 bg-[#FFFF00] shadow-[4px_4px_0px_0px_#000000] font-mono"
    >
      <header className="border-b-4 border-red-600 bg-red-600 text-white px-6 py-4">
        <h2 className="text-xl sm:text-2xl font-bold uppercase tracking-tight flex items-center gap-3">
          <ShieldAlert size={24} aria-hidden="true" />
          {titulo}
        </h2>
      </header>

      <div className="px-6 py-6">
        <p className="mb-6 text-sm leading-relaxed break-words">{mensaje}</p>

        <div className="flex flex-wrap gap-3">
          <button
            type="button"
            onClick={onReintentar}
            disabled={reintentando}
            className="inline-flex items-center gap-2 px-5 py-3 bg-black text-white font-bold border-4 border-black hover:bg-white hover:text-black disabled:opacity-60 disabled:cursor-not-allowed"
          >
            <RotateCcw
              size={18}
              aria-hidden="true"
              className={reintentando ? 'animate-spin' : undefined}
            />
            {reintentando ? 'Reintentando...' : 'Reintentar'}
          </button>

          {extra}
        </div>
      </div>
    </section>
  );
}

export default SkeletonBloque;
