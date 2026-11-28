import { useCallback } from 'react';
import { useQuery } from '@tanstack/react-query';
import { apiUrl } from '../lib/rutas';

/**
 * Estado de sesion devuelto por GET /api/v1/sesion.php.
 */
export type EstadoSesion = {
  autenticado: boolean;
  id_usuario?: number;
  nombre?: string;
  rol?: string;
};

type RespuestaSesion = {
  success: boolean;
  data?: EstadoSesion;
  error?: string;
  code?: string;
};

export type UseSesionResult = {
  sesion: EstadoSesion | null;
  cargando: boolean;
  error: string | null;
  refetchSesion: () => void;
};

/**
 * Clave unica y estable de la cache. React Query deduplica por esta clave:
 * todos los componentes que llaman a useSesion() comparten una sola peticion
 * en vuelo (App y cualquier panel montado a la vez).
 */
export const SESION_QUERY_KEY = ['sesion'] as const;

/**
 * Consulta el estado de la sesion al backend.
 *
 * Un HTTP 401 NO es un error de red: significa simplemente que no hay
 * sesion activa, por lo que se devuelve un estado valido con
 * { autenticado: false } para que la UI pueda mostrar la pantalla de
 * "sesion requerida" en lugar de un error generico.
 */
const consultarSesion = async (): Promise<EstadoSesion> => {
  const respuesta = await fetch(apiUrl('sesion.php'), {
    method: 'GET',
    credentials: 'same-origin',
    headers: {
      Accept: 'application/json',
    },
  });

  const texto = await respuesta.text();
  let json: RespuestaSesion;

  try {
    json = JSON.parse(texto || '{}') as RespuestaSesion;
  } catch {
    throw new Error('Respuesta invalida del servidor al consultar la sesion');
  }

  if (respuesta.status === 401) {
    // Estado legitimo: no hay sesion activa.
    return { autenticado: false };
  }

  if (!respuesta.ok) {
    throw new Error(json.error || `No se pudo consultar la sesion (HTTP ${respuesta.status})`);
  }

  if (!json.success || !json.data) {
    throw new Error(json.error || 'El servidor no devolvio informacion de sesion valida');
  }

  return json.data;
};

/**
 * useSesion
 *
 * Hook de estado de sesion con role-gating.
 *
 * - `sesion`: estado actual o null mientras carga.
 * - `cargando`: true durante la resolucion inicial (API v5: isPending).
 * - `error`: mensaje de error cuando la consulta falla.
 * - `refetchSesion`: fuerza una nueva consulta de la sesion.
 *
 * Los nombres devueltos se mantienen intactos a proposito: App y los paneles
 * consumen `cargando`, no el `isPending` interno de React Query v5.
 */
export const useSesion = (): UseSesionResult => {
  const consulta = useQuery({
    queryKey: SESION_QUERY_KEY,
    queryFn: consultarSesion,
    // 5 minutos: dentro de la ventana no se repite el GET aunque el usuario
    // cambie de vista, y el estado se comparte con los demas consumidores.
    staleTime: 5 * 60 * 1000,
    gcTime: 10 * 60 * 1000,
    retry: 1,
    // En movil, volver a la pestana no debe disparar una peticion extra.
    refetchOnWindowFocus: false,
  });

  const refetchSesion = useCallback(() => {
    void consulta.refetch();
  }, [consulta]);

  return {
    sesion: consulta.data ?? null,
    // v5: isPending = no hay datos todavia (equivalente al antiguo isLoading).
    cargando: consulta.isPending,
    error: consulta.error instanceof Error ? consulta.error.message : null,
    refetchSesion,
  };
};

export default useSesion;
