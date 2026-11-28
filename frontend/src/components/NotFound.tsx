import React from 'react';
import { ArrowLeft, Home } from 'lucide-react';
import { urlRaiz } from '../lib/rutas';

/**
 * NotFound: vista 404 con estetica brutalista SENA.
 *
 * Fondo amarillo (#FFFF00), texto negro puro, bordes marcados de 4px,
 * sombra dura desplazada y tipografia monoespaciada. Muestra la ruta
 * solicitada para que el usuario reporte la referencia exacta.
 */
const NotFound: React.FC = () => {
  const rutaSolicitada =
    typeof window !== 'undefined' ? window.location.pathname : '(ruta desconocida)';
  const destinoInicio = urlRaiz();

  return (
    <main className="min-h-screen bg-[#FFFF00] text-black font-mono flex items-center justify-center p-6">
      <section className="w-full max-w-2xl border-4 border-black bg-[#FFFF00] shadow-[4px_4px_0px_0px_#000000]">
        <header className="border-b-4 border-black bg-black text-white px-6 py-4">
          <h1 className="text-3xl sm:text-4xl font-bold uppercase tracking-tight">
            404 | Recurso no encontrado
          </h1>
        </header>

        <div className="px-6 py-8">
          <p className="text-lg font-bold uppercase mb-4">
            La ruta solicitada no existe en este sistema.
          </p>

          <div className="border-4 border-black bg-white px-4 py-3 mb-6 overflow-x-auto">
            <span className="block text-xs uppercase font-bold mb-1">Ruta solicitada</span>
            <code className="text-sm font-bold break-all">{rutaSolicitada}</code>
          </div>

          <p className="mb-8 text-sm leading-relaxed">
            Verifica el enlace digitado o regresa al inicio para continuar con el sistema de
            almuerzos subsidiados.
          </p>

          <a
            href={destinoInicio}
            className="inline-flex items-center gap-2 px-5 py-3 bg-black text-white font-bold border-4 border-black hover:bg-white hover:text-black focus:outline-none focus-visible:shadow-[4px_4px_0px_0px_#000000]"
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
