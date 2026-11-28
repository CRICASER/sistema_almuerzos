import React from 'react';
import { ArrowLeft, Home } from 'lucide-react';
import { urlRaiz } from '../lib/rutas';

/**
 * NotFound: vista 404 con la identidad institucional SENA.
 *
 * Tarjeta blanca rounded-xl con borde #CBD5E1, encabezado verde oscuro
 * #144522 y accion principal en verde #2e7d32. Muestra la ruta solicitada
 * para que el usuario reporte la referencia exacta.
 */
const NotFound: React.FC = () => {
  const rutaSolicitada =
    typeof window !== 'undefined' ? window.location.pathname : '(ruta desconocida)';
  const destinoInicio = urlRaiz();

  return (
    <main className="flex min-h-screen items-center justify-center bg-[#F8FAFC] p-6">
      <section className="w-full max-w-lg overflow-hidden rounded-xl border border-[#CBD5E1] bg-white shadow-md">
        <header className="rounded-t-xl border-b border-[#CBD5E1] bg-[#144522] px-6 py-5 text-white">
          <h1 className="text-2xl font-semibold sm:text-3xl">404 · Recurso no encontrado</h1>
        </header>

        <div className="px-6 py-8">
          <p className="mb-4 text-base font-semibold text-[#0B3B1E]">
            La ruta solicitada no existe en este sistema.
          </p>

          <div className="mb-6 overflow-x-auto rounded-lg border border-[#CBD5E1] bg-slate-50 px-4 py-3">
            <span className="mb-1 block text-xs font-medium text-slate-500">Ruta solicitada</span>
            <code className="break-all text-sm text-slate-700">{rutaSolicitada}</code>
          </div>

          <p className="mb-8 text-sm leading-relaxed text-slate-600">
            Verifica el enlace digitado o regresa al inicio para continuar con el sistema de
            almuerzos subsidiados.
          </p>

          <a
            href={destinoInicio}
            className="flex w-full items-center justify-center gap-2 rounded-lg bg-[#2e7d32] px-5 py-3 text-sm font-semibold text-white transition-colors hover:bg-[#1b5e20] focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-[#2e7d32] focus-visible:ring-offset-2"
          >
            <Home size={18} aria-hidden="true" />
            <ArrowLeft size={18} aria-hidden="true" />
            Volver al inicio
          </a>
        </div>
      </section>
    </main>
  );
};

export default NotFound;
