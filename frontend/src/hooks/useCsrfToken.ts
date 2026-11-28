import { useCallback } from 'react';
import { useQuery } from '@tanstack/react-query';
import { apiUrl } from '../lib/rutas';

/**
 * Respuesta del endpoint GET /api/v1/csrf.php.
 * { "success": true, "data": { "csrf_token": "..." } }
 */
export type CsrfTokenResponse = {
  success: boolean;
  data?: {
    csrf_token?: string;
  };
  error?: string;
  code?: string;
};

export type UseCsrfTokenResult = {
  csrfToken: string | null;
  isLoading: boolean;
  error: Error | null;
  refetchCsrf: () => Promise<string>;
};

/**
 * Clave unica de la cache. Al ser la misma para todos los consumidores
 * (App, AprendizPanel y CanjeCocinaScanner), React Query deduplica la
 * peticion: si los tres piden el token al montar, sale UN solo GET.
 */
export const CSRF_QUERY_KEY = ['csrf-token'] as const;

/**
 * Descarga y valida el token CSRF de la sesion activa.
 *
 * El token se pide al backend porque la sesion PHP es la unica fuente
 * valida: el navegador solo lo obtiene via GET con 'credentials: same-origin',
 * de modo que la cookie de sesion viaja al servidor y este responde con el
 * token ya vinculado a esa sesion.
 */
const descargarToken = async (): Promise<string> => {
  const respuesta = await fetch(apiUrl('csrf.php'), {
    method: 'GET',
    credentials: 'same-origin',
    headers: {
      Accept: 'application/json',
    },
  });

  const texto = await respuesta.text();
  let json: CsrfTokenResponse;

  try {
    json = JSON.parse(texto || '{}') as CsrfTokenResponse;
  } catch {
    throw new Error('Respuesta invalida del servidor al solicitar el token CSRF');
  }

  if (!respuesta.ok) {
    throw new Error(json.error || `No se pudo obtener el token CSRF (HTTP ${respuesta.status})`);
  }

  if (!json.success) {
    throw new Error(json.error || 'El servidor no devolvio un token CSRF valido');
  }

  const token = json.data?.csrf_token;
  if (!token || token.trim() === '') {
    throw new Error('El servidor devolvio un token CSRF vacio');
  }

  return token;
};

/**
 * useCsrfToken
 *
 * Hook de consumo dinamico del token CSRF.
 *
 * - `csrfToken`: token actual o null mientras carga / si hay error.
 * - `isLoading`: true durante la primera carga o una recarga manual
 *   (por dentro es el `isPending` de React Query v5).
 * - `error`: ultimo error ocurrido, listo para mostrarse en la UI.
 * - `refetchCsrf`: fuerza la recarga y resuelve con el token valido.
 *
 * Uso tipico antes de un POST:
 *
 *   const { csrfToken, refetchCsrf } = useCsrfToken();
 *   const token = csrfToken ?? (await refetchCsrf());
 */
export const useCsrfToken = (): UseCsrfTokenResult => {
  const consulta = useQuery({
    queryKey: CSRF_QUERY_KEY,
    queryFn: descargarToken,
    // 10 minutos: el token sigue viviendo en la sesion PHP; aqui solo se
    // evita volver a pedirlo en cada montaje y en cada panel.
    staleTime: 10 * 60 * 1000,
    gcTime: 30 * 60 * 1000,
    retry: 1,
    // No re-pedir el token al volver a la pestana (ahorra datos en movil).
    refetchOnWindowFocus: false,
  });

  const refetchCsrf = useCallback(async (): Promise<string> => {
    const resultado = await consulta.refetch();

    if (resultado.error) {
      throw resultado.error instanceof Error
        ? resultado.error
        : new Error('No se pudo obtener el token CSRF');
    }

    const token = resultado.data;
    if (!token || token.trim() === '') {
      throw new Error('No se pudo obtener el token CSRF');
    }

    return token;
  }, [consulta]);

  return {
    csrfToken: consulta.data ?? null,
    // Nombre publico intacto; por dentro, la API v5 (isPending).
    isLoading: consulta.isPending,
    error: consulta.error instanceof Error ? consulta.error : null,
    refetchCsrf,
  };
};

export default useCsrfToken;
