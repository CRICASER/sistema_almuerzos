import type { ReactNode } from 'react';
import { RotateCcw, ShieldAlert } from 'lucide-react';

type TarjetaErrorProps = {
  /** Titulo corto del aviso (por defecto "Error de conexión"). */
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
 * TarjetaError: aviso de error con la identidad institucional limpia.
 *
 * Estilo bg-red-50 + borde red-200 + texto red-900 sobre radio rounded-xl,
 * con el boton Reintentar conectado al refetch de la consulta que fallo.
 * Sustituye al skeleton cuando la peticion falla, asi que conserva el mismo
 * ancho util (max-w-2xl desde el contenedor que lo usa) y el mismo ritmo
 * vertical para no provocar saltos de layout.
 */
export function TarjetaError({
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
      className="rounded-xl border border-red-200 bg-red-50 p-6 text-red-900 shadow-sm"
    >
      <div className="flex items-start gap-3">
        <span className="mt-0.5 flex h-10 w-10 shrink-0 items-center justify-center rounded-lg bg-red-100 text-red-700">
          <ShieldAlert size={20} aria-hidden="true" />
        </span>

        <div className="min-w-0">
          <h2 className="text-lg font-semibold text-red-900">{titulo}</h2>
          <p className="mt-1 break-words text-sm leading-relaxed text-red-800">{mensaje}</p>
        </div>
      </div>

      <div className="mt-5 flex flex-wrap gap-3">
        <button
          type="button"
          onClick={onReintentar}
          disabled={reintentando}
          className="inline-flex items-center gap-2 rounded-lg bg-[#2e7d32] px-5 py-3 text-sm font-semibold text-white transition-colors hover:bg-[#1b5e20] focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-[#2e7d32] focus-visible:ring-offset-2 disabled:cursor-not-allowed disabled:opacity-60"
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
    </section>
  );
}

export default TarjetaError;
