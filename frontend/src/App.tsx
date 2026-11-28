import { useEffect, useState } from 'react';
import { QrCode, ScanLine, ShieldAlert, User } from 'lucide-react';
import AprendizPanel from '@/components/AprendizPanel';
import CanjeCocinaScanner from '@/components/CanjeCocinaScanner';
import NotFound from '@/components/NotFound';
import { SkeletonApp } from '@/components/SkeletonLoader';
import { TarjetaError } from '@/components/TarjetaError';
import { useCsrfToken } from '@/hooks/useCsrfToken';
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
 *
 * Identidad visual institucional (SENA): tarjetas blancas con borde
 * #CBD5E1, radio rounded-xl, sombra suave, acentos en verde #2e7d32 y
 * encabezados en #0B3B1E / #144522, igual que login.php y estilos.css.
 *
 * Rendimiento (WPO movil):
 * - useSesion() y useCsrfToken() se invocan en el mismo render de montaje,
 *   de modo que sus dos GET salen EN PARALELO (antes el CSRF solo se pedia
 *   cuando montaba el panel, en serie detras de la sesion).
 * - Ambas consultas comparten queryKey estable, asi que React Query
 *   deduplica: los paneles que tambien llaman a los hooks reutilizan la
 *   respuesta cacheada en vez de repetir la peticion.
 * - Mientras se resuelve la sesion se pinta un skeleton con las dimensiones
 *   reales del layout final, para no provocar Layout Shift (CLS).
 */
const App = () => {
  const [ruta, setRuta] = useState<string>(() =>
    typeof window !== 'undefined' ? normalizarRuta(window.location.pathname) : '',
  );
  const [vista, setVista] = useState<Vista>('aprendiz');

  // Ambas consultas se disparan en paralelo al montar. El token CSRF se
  // calienta aqui para que AprendizPanel/CanjeCocinaScanner lo encuentren
  // ya en cache cuando se monten (misma queryKey => una sola peticion).
  const { sesion, cargando, error, refetchSesion } = useSesion();
  useCsrfToken();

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
  //
  // El skeleton reutiliza el armazon de la vista autenticada (mismo
  // contenedor, mismo ancho de encabezado y de panel) con las alturas
  // medidas de los componentes reales; al llegar la sesion solo cambia el
  // contenido interno, no la estructura de la pagina.
  // -------------------------------------------------------------------
  if (cargando) {
    return <SkeletonApp />;
  }

  // -------------------------------------------------------------------
  // Error de red al consultar la sesion.
  // -------------------------------------------------------------------
  if (error && !sesion) {
    return (
      <main className="min-h-screen bg-[#F8FAFC] py-10">
        <div className="mx-auto max-w-2xl px-6">
          <TarjetaError
            titulo="No se pudo verificar la sesión"
            mensaje={error}
            onReintentar={refetchSesion}
            extra={
              <a
                href={RUTA_LOGIN}
                className="inline-flex items-center gap-2 rounded-lg border border-[#CBD5E1] bg-white px-5 py-3 text-sm font-semibold text-[#0B3B1E] transition-colors hover:bg-slate-50 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-[#2e7d32] focus-visible:ring-offset-2"
              >
                Ir al inicio de sesión
              </a>
            }
          />
        </div>
      </main>
    );
  }

  // -------------------------------------------------------------------
  // Caso 2: usuario no autenticado.
  // -------------------------------------------------------------------
  if (!autenticado) {
    return (
      <main className="min-h-screen bg-[#F8FAFC] flex items-center justify-center p-6">
        <section className="w-full max-w-md overflow-hidden rounded-xl border border-[#CBD5E1] bg-white shadow-md">
          <header className="rounded-t-xl border-b border-[#CBD5E1] bg-[#144522] px-6 py-5 text-white">
            <h1 className="flex items-center gap-3 text-xl font-semibold sm:text-2xl">
              <ShieldAlert size={24} aria-hidden="true" />
              Sesión requerida
            </h1>
          </header>

          <div className="px-6 py-8">
            <p className="mb-4 text-base font-semibold text-[#0B3B1E]">
              Debes iniciar sesión para acceder al sistema de almuerzos subsidiados.
            </p>

            <p className="mb-8 text-sm leading-relaxed text-slate-600">
              El acceso está reservado para aprendices, personal de cocina y administradores
              registrados por el SENA. Al autenticarte, tu rol determina los módulos
              disponibles.
            </p>

            <a
              href={RUTA_LOGIN}
              className="flex w-full items-center justify-center gap-2 rounded-lg bg-[#2e7d32] px-5 py-3 text-sm font-semibold text-white transition-colors hover:bg-[#1b5e20] focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-[#2e7d32] focus-visible:ring-offset-2"
            >
              <User size={18} aria-hidden="true" />
              Iniciar sesión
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
      <main className="min-h-screen bg-[#F8FAFC] flex items-center justify-center p-6">
        <section className="w-full max-w-md overflow-hidden rounded-xl border border-[#CBD5E1] bg-white shadow-md">
          <header className="rounded-t-xl border-b border-[#CBD5E1] bg-[#144522] px-6 py-5 text-white">
            <h1 className="flex items-center gap-3 text-xl font-semibold sm:text-2xl">
              <ShieldAlert size={24} aria-hidden="true" />
              Acceso denegado
            </h1>
          </header>

          <div className="px-6 py-8">
            <p className="mb-4 text-base font-semibold text-[#0B3B1E]">
              Tu rol de Aprendiz no tiene permisos para el módulo de Cocina.
            </p>

            <p className="mb-8 text-sm leading-relaxed text-slate-600">
              El módulo de Cocina y el escáner de códigos QR solo están disponibles para
              personal de Cocina y Administradores.
            </p>

            <button
              type="button"
              onClick={() => navegar('aprendiz')}
              className="flex w-full items-center justify-center gap-2 rounded-lg bg-[#2e7d32] px-5 py-3 text-sm font-semibold text-white transition-colors hover:bg-[#1b5e20] focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-[#2e7d32] focus-visible:ring-offset-2"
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

  const claseBotonNav = (activa: boolean): string =>
    `inline-flex items-center gap-2 rounded-lg px-4 py-2 text-sm font-semibold transition-colors focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-[#2e7d32] focus-visible:ring-offset-2 ${
      activa
        ? 'bg-[#2e7d32] text-white shadow-sm'
        : 'border border-[#CBD5E1] bg-white text-slate-700 hover:bg-slate-50'
    }`;

  return (
    <main className="min-h-screen bg-[#F8FAFC] py-10">
      <header className="mx-auto mb-8 max-w-3xl px-6">
        <div className="flex min-h-[80px] flex-wrap items-center justify-between gap-3 rounded-xl border border-[#CBD5E1] bg-white px-5 py-4 shadow-sm">
          <div className="flex items-center gap-3">
            <span className="flex h-10 w-10 items-center justify-center rounded-lg bg-[#f2f8f3] text-[#2e7d32]">
              <User size={20} aria-hidden="true" />
            </span>
            <div className="leading-tight">
              <div className="text-sm font-semibold text-[#0B3B1E]">
                {sesion?.nombre || 'Usuario activo'}
              </div>
              <div className="mt-0.5 text-xs font-medium text-slate-500">
                Rol: {rol || 'aprendiz'}
              </div>
            </div>
          </div>

          <nav className="flex flex-wrap gap-2" aria-label="Secciones del sistema">
            <button
              type="button"
              onClick={() => navegar('aprendiz')}
              aria-current={vistaEfectiva === 'aprendiz' ? 'page' : undefined}
              className={claseBotonNav(vistaEfectiva === 'aprendiz')}
            >
              <QrCode size={18} aria-hidden="true" />
              Aprendiz
            </button>

            {esOperador && (
              <button
                type="button"
                onClick={() => navegar('cocina')}
                aria-current={vistaEfectiva === 'cocina' ? 'page' : undefined}
                className={claseBotonNav(vistaEfectiva === 'cocina')}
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
