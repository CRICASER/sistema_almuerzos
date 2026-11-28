import { useEffect, useState } from 'react';
import { QrCode, ScanLine, ShieldAlert, User } from 'lucide-react';
import AprendizPanel from '@/components/AprendizPanel';
import CanjeCocinaScanner from '@/components/CanjeCocinaScanner';
import NotFound from '@/components/NotFound';
import { useSesion } from '@/hooks/useSesion';
import { esRutaRaiz, normalizarRuta, RUTA_LOGIN, urlVista } from '@/lib/rutas';

type Vista = 'aprendiz' | 'cocina';

const VISTAS_VALIDAS: readonly Vista[] = ['aprendiz', 'cocina'];
const ROLES_COCINA: readonly string[] = ['cocina', 'administrador'];

/**
 * App: shell de la SPA con guard de sesion y control de acceso por rol.
 *
 * No se usa react-router-dom: el enrutado se resuelve con el estado de
 * 'vista' mas la ruta actual del navegador (History API). Las rutas se
 * normalizan restando la base de la aplicacion para que el despliegue en
 * '/sistema_almuerzos/frontend/dist/' se reconozca como la raiz y no
 * dispare la vista 404 por error.
 *
 * Reglas de acceso:
 * - Sin sesion activa  -> pantalla de "sesion requerida".
 * - Rol 'aprendiz'     -> solo vista de Aprendiz; '/cocina' queda bloqueada.
 * - Rol cocina/admin   -> vista de escaner por defecto en la raiz y acceso
 *                         completo a '/cocina'.
 */
const App = () => {
  const [ruta, setRuta] = useState<string>(() =>
    typeof window !== 'undefined' ? normalizarRuta(window.location.pathname) : '',
  );
  const [vista, setVista] = useState<Vista>('aprendiz');
  const { sesion, cargando, error, refetchSesion } = useSesion();

  const autenticado = sesion?.autenticado === true;
  const rol = sesion?.rol ?? '';
  const esOperador = ROLES_COCINA.includes(rol);

  // Sincroniza la vista con la ruta normalizada al montar y al navegar
  // con los botones del historial del navegador.
  useEffect(() => {
    const resolverVista = (pathname: string): Vista | null => {
      const actual = normalizarRuta(pathname);

      if (esRutaRaiz(actual)) {
        return 'aprendiz';
      }

      return VISTAS_VALIDAS.includes(actual as Vista) ? (actual as Vista) : null;
    };

    const aplicarRuta = () => {
      setRuta(normalizarRuta(window.location.pathname));

      const actual = resolverVista(window.location.pathname);
      if (actual) {
        setVista(actual);
      }
    };

    aplicarRuta();

    window.addEventListener('popstate', aplicarRuta);
    return () => {
      window.removeEventListener('popstate', aplicarRuta);
    };
  }, []);

  const rutaActual = normalizarRuta(ruta);
  const vistaValida = esRutaRaiz(rutaActual)
    ? true
    : VISTAS_VALIDAS.includes(rutaActual as Vista);

  const navegar = (destino: Vista) => {
    window.history.pushState({}, '', urlVista(destino));
    setRuta(normalizarRuta(window.location.pathname));
    setVista(destino);
  };

  // -------------------------------------------------------------------
  // Caso 1: resolviendo el estado de la sesion.
  // -------------------------------------------------------------------
  if (cargando) {
    return (
      <main className="min-h-screen bg-[#FFFF00] text-black font-mono flex items-center justify-center p-6">
        <section className="w-full max-w-lg border-4 border-black bg-[#FFFF00] shadow-[4px_4px_0px_0px_#000000] p-8 text-center">
          <div
            role="status"
            aria-live="polite"
            className="text-2xl font-bold uppercase tracking-tight"
          >
            Verificando sesion...
          </div>
          <p className="mt-4 text-sm font-bold uppercase">Sistema de Almuerzos Subsidiados SENA</p>
          <div
            className="mt-6 mx-auto h-4 w-2/3 border-4 border-black bg-white overflow-hidden"
            aria-hidden="true"
          >
            <div className="h-full w-1/3 bg-black animate-pulse" />
          </div>
        </section>
      </main>
    );
  }

  // -------------------------------------------------------------------
  // Error de red al consultar la sesion.
  // -------------------------------------------------------------------
  if (error && !sesion) {
    return (
      <main className="min-h-screen bg-[#FFFF00] text-black font-mono flex items-center justify-center p-6">
        <section className="w-full max-w-lg border-4 border-black bg-[#FFFF00] shadow-[4px_4px_0px_0px_#000000] p-8">
          <div role="alert" className="text-2xl font-bold uppercase tracking-tight">
            No se pudo verificar la sesion
          </div>
          <p className="mt-4 text-sm leading-relaxed">{error}</p>
          <div className="mt-6 flex flex-wrap gap-3">
            <button
              type="button"
              onClick={refetchSesion}
              className="px-5 py-3 bg-black text-white font-bold border-4 border-black hover:bg-white hover:text-black"
            >
              Reintentar
            </button>
            <a
              href={RUTA_LOGIN}
              className="px-5 py-3 bg-white text-black font-bold border-4 border-black"
            >
              Ir al inicio de sesion
            </a>
          </div>
        </section>
      </main>
    );
  }

  // -------------------------------------------------------------------
  // Caso 2: usuario no autenticado.
  // -------------------------------------------------------------------
  if (!autenticado) {
    return (
      <main className="min-h-screen bg-[#FFFF00] text-black font-mono flex items-center justify-center p-6">
        <section className="w-full max-w-xl border-4 border-black bg-[#FFFF00] shadow-[4px_4px_0px_0px_#000000]">
          <header className="border-b-4 border-black bg-black text-white px-6 py-4">
            <h1 className="text-2xl sm:text-3xl font-bold uppercase tracking-tight flex items-center gap-3">
              <ShieldAlert size={26} aria-hidden="true" />
              Sesion requerida
            </h1>
          </header>

          <div className="px-6 py-8">
            <p className="text-lg font-bold uppercase mb-4">
              Debes iniciar sesion para acceder al sistema de almuerzos subsidiados.
            </p>

            <p className="mb-8 text-sm leading-relaxed">
              El acceso esta reservado para aprendices, personal de cocina y administradores
              registrados por el SENA. Autenticandote, tu rol determinara los modulos
              disponibles.
            </p>

            <a
              href={RUTA_LOGIN}
              className="inline-flex items-center gap-2 px-5 py-3 bg-black text-white font-bold border-4 border-black hover:bg-white hover:text-black"
            >
              <User size={18} aria-hidden="true" />
              Iniciar sesion
            </a>
          </div>
        </section>
      </main>
    );
  }

  // -------------------------------------------------------------------
  // Ruta desconocida (usuario autenticado pero URL invalida).
  // -------------------------------------------------------------------
  if (!vistaValida) {
    return <NotFound />;
  }

  // -------------------------------------------------------------------
  // Caso 3: aprendiz que intenta entrar al modulo de cocina.
  // -------------------------------------------------------------------
  if (rutaActual === 'cocina' && !esOperador) {
    return (
      <main className="min-h-screen bg-[#FFFF00] text-black font-mono flex items-center justify-center p-6">
        <section className="w-full max-w-xl border-4 border-black bg-[#FFFF00] shadow-[4px_4px_0px_0px_#000000]">
          <header className="border-b-4 border-black bg-black text-white px-6 py-4">
            <h1 className="text-2xl sm:text-3xl font-bold uppercase tracking-tight flex items-center gap-3">
              <ShieldAlert size={26} aria-hidden="true" />
              Acceso denegado
            </h1>
          </header>

          <div className="px-6 py-8">
            <p className="text-lg font-bold uppercase mb-4">
              ACCESO DENEGADO: Tu rol de Aprendiz no tiene permisos para el modulo de Cocina
            </p>

            <p className="mb-8 text-sm leading-relaxed">
              El modulo de Cocina y el escaner de codigos QR solo estan disponibles para
              personal de Cocina y Administradores.
            </p>

            <button
              type="button"
              onClick={() => navegar('aprendiz')}
              className="inline-flex items-center gap-2 px-5 py-3 bg-black text-white font-bold border-4 border-black hover:bg-white hover:text-black"
            >
              <QrCode size={18} aria-hidden="true" />
              Volver a mi ficha de Aprendiz
            </button>
          </div>
        </section>
      </main>
    );
  }

  // -------------------------------------------------------------------
  // Caso 4: rol con acceso al modulo de cocina.
  //   En la raiz se muestra por defecto el escaner.
  // -------------------------------------------------------------------
  const vistaEfectiva: Vista =
    esOperador && esRutaRaiz(rutaActual) ? 'cocina' : vista === 'cocina' ? 'cocina' : 'aprendiz';

  return (
    <main className="min-h-screen bg-neutral-100 py-10">
      <header className="mx-auto mb-8 max-w-3xl px-6">
        <div className="border-4 border-black bg-[#FFFF00] shadow-[4px_4px_0px_0px_#000000] px-4 py-3 font-mono flex flex-wrap items-center justify-between gap-3">
          <div className="flex items-center gap-3">
            <User size={20} aria-hidden="true" />
            <div>
              <div className="font-bold uppercase text-sm leading-tight">
                {sesion?.nombre || 'Usuario activo'}
              </div>
              <div className="text-xs uppercase font-bold leading-tight">
                Rol: {rol || 'aprendiz'}
              </div>
            </div>
          </div>

          <nav className="flex flex-wrap gap-3">
            <button
              type="button"
              onClick={() => navegar('aprendiz')}
              className={`flex items-center gap-2 border-4 border-black px-4 py-2 font-mono font-bold ${
                vistaEfectiva === 'aprendiz' ? 'bg-black text-white' : 'bg-white text-black'
              }`}
            >
              <QrCode size={18} aria-hidden="true" />
              Aprendiz
            </button>

            {esOperador && (
              <button
                type="button"
                onClick={() => navegar('cocina')}
                className={`flex items-center gap-2 border-4 border-black px-4 py-2 font-mono font-bold ${
                  vistaEfectiva === 'cocina' ? 'bg-black text-white' : 'bg-white text-black'
                }`}
              >
                <ScanLine size={18} aria-hidden="true" />
                Cocina
              </button>
            )}
          </nav>
        </div>
      </header>

      {vistaEfectiva === 'aprendiz' ? <AprendizPanel /> : <CanjeCocinaScanner />}
    </main>
  );
};

export default App;
