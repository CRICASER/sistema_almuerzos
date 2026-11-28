/**
 * lib/rutas.ts
 *
 * Centraliza la resolucion de rutas y de la base de la API para que el
 * cliente React funcione igual en desarrollo (servidor Vite con proxy) y en
 * produccion (build servida por Apache bajo /sistema_almuerzos/frontend/dist/).
 */

/**
 * Prefijos de despliegue conocidos. El mas largo tiene prioridad para
 * evitar que '/sistema_almuerzos/' se coma '/sistema_almuerzos/frontend/dist/'.
 */
export const PREFIJOS_DESPLIEGUE: readonly string[] = [
  '/sistema_almuerzos/frontend/dist',
  '/sistema_almuerzos',
  '/sistema_almuerzos/api',
];

/**
 * Base publica de la API. En desarrollo el proxy de Vite expone '/api' y
 * redirige a http://127.0.0.1/sistema_almuerzos. En produccion se apunta
 * directamente a la ruta real bajo el proyecto en htdocs.
 */
export const API_BASE: string = import.meta.env.DEV
  ? '/api/v1'
  : '/sistema_almuerzos/api/v1';

/**
 * Construye la URL completa de un endpoint de la API v1.
 *
 * @param endpoint Nombre del archivo, por ejemplo 'csrf.php' o 'reservar.php'.
 * @returns URL absoluta relativa a la raiz del sitio.
 */
export const apiUrl = (endpoint: string): string => {
  const limpio = endpoint.replace(/^\/+/, '');
  return `${API_BASE}/${limpio}`;
};

/**
 * Normaliza el nombre de la ruta restando la base de la aplicacion.
 *
 * '/sistema_almuerzos/frontend/dist/' -> ''
 * '/sistema_almuerzos/frontend/dist/cocina' -> 'cocina'
 * '/sistema_almuerzos/frontend/dist/index.html' -> ''
 * '/' -> ''
 *
 * @param pathname Ruta absoluta del navegador.
 * @returns Segmento de ruta sin base, sin barras inicial/final y sin query.
 */
export const normalizarRuta = (pathname: string): string => {
  let ruta = pathname || '/';

  try {
    ruta = decodeURIComponent(ruta);
  } catch {
    // Si el path trae percent-encoding invalido se usa tal cual.
  }

  // Quita query string y hash por si llegaran dentro del pathname.
  ruta = ruta.split('?')[0].split('#')[0];

  // Restar la base de Vite cuando el build declara una ruta publica propia.
  const baseVite = import.meta.env.BASE_URL;
  if (baseVite && baseVite !== '/' && ruta.startsWith(baseVite)) {
    ruta = ruta.slice(baseVite.length);
  }

  // Restar los prefijos de despliegue conocidos, priorizando el mas largo.
  const prefijos = [...PREFIJOS_DESPLIEGUE].sort((a, b) => b.length - a.length);
  for (const prefijo of prefijos) {
    if (ruta === prefijo || ruta.startsWith(`${prefijo}/`)) {
      ruta = ruta.slice(prefijo.length);
      break;
    }
  }

  ruta = ruta.replace(/^\/+/, '').replace(/\/+$/, '');

  // 'index.html' representa la raiz de la SPA.
  if (ruta === 'index.html') {
    return '';
  }

  return ruta;
};

/**
 * Indica si una ruta normalizada corresponde a la vista principal.
 * La raiz ('') y 'index.html' son equivalentes.
 */
export const esRutaRaiz = (ruta: string): boolean => ruta === '' || ruta === 'index.html';

/**
 * Construye la URL publica de la vista principal respetando el prefijo
 * de despliegue bajo el que se esta sirviendo la aplicacion.
 */
export const urlRaiz = (): string => {
  const pathname = typeof window !== 'undefined' ? window.location.pathname : '/';
  const prefijo = PREFIJOS_DESPLIEGUE.find(
    (p) => pathname === p || pathname.startsWith(`${p}/`),
  );

  if (prefijo) {
    return `${prefijo}/`;
  }

  return import.meta.env.BASE_URL || '/';
};

/**
 * Ruta del formulario de inicio de sesion PHP.
 *
 * El proyecto legacy expone 'login.php' en la raiz de /sistema_almuerzos/.
 * 'index.php' actua como punto de entrada alternativo cuando el usuario ya
 * esta autenticado y el sistema lo redirige al panel correspondiente.
 */
export const RUTA_LOGIN: string = '/sistema_almuerzos/login.php';

/**
 * Construye la URL publica de una vista interna de la SPA ('aprendiz' | 'cocina').
 * Respeta el prefijo de despliegue activo.
 */
export const urlVista = (vista: string): string => {
  const base = urlRaiz();
  return vista === 'aprendiz' ? base : `${base.replace(/\/+$/, '')}/${vista}`;
};
