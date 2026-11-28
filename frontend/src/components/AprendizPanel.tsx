import React, { useState } from 'react';
import { useMutation } from '@tanstack/react-query';
import { Loader2, QrCode, RotateCcw, Ticket } from 'lucide-react';
import {
  CrearReservaInputSchema,
  ReservaData,
  ReservaResponseSchema,
} from '../schemas/reserva.schema';
import { useCsrfToken } from '../hooks/useCsrfToken';
import { SkeletonPanelAprendiz } from './SkeletonLoader';
import { TarjetaError } from './TarjetaError';
import { apiUrl } from '../lib/rutas';

type Props = {
  csrfTokenProp?: string;
};

type CrearReservaResponse = {
  success: boolean;
  data?: unknown;
  error?: string;
  code?: string;
};

/**
 * AprendizPanel: componente autónomo para reservar ficha.
 * - Obtiene el token CSRF dinamicamente via useCsrfToken() (GET /api/v1/csrf.php).
 * - POST /api/v1/reservar.php con header X-CSRF-Token y credentials same-origin.
 * - Valida respuesta con ReservaResponseSchema.safeParse.
 *
 * Identidad visual: tarjeta blanca rounded-xl con borde #CBD5E1 y sombra
 * suave, titulo en #0B3B1E y accion principal en verde institucional
 * #2e7d32 (hover #1b5e20), igual que login.php.
 *
 * Estados de carga (WPO movil):
 * - Mientras el token CSRF no está disponible se pinta <SkeletonPanelAprendiz />,
 *   que replica las dimensiones reales de la tarjeta (min-h-[200px]) para no
 *   provocar Layout Shift cuando llegan los datos.
 * - Si la petición del token falla, el skeleton desaparece y se muestra la
 *   TarjetaError (fondo rojo suave) con su botón Reintentar, conectado a
 *   refetchCsrf() de React Query.
 */
const AprendizPanel: React.FC<Props> = ({ csrfTokenProp }) => {
  const [error, setError] = useState<string | null>(null);
  const [reserva, setReserva] = useState<ReservaData | null>(null);
  const [reintentandoCsrf, setReintentandoCsrf] = useState(false);
  const {
    csrfToken,
    isLoading: csrfLoading,
    error: csrfError,
    refetchCsrf,
  } = useCsrfToken();

  /**
   * Resuelve el token CSRF a usar en el POST. Si todavia no esta cargado,
   * fuerza su obtencion antes de enviar la peticion.
   */
  const resolverTokenCsrf = async (): Promise<string> => {
    if (csrfTokenProp && csrfTokenProp.trim() !== '') {
      return csrfTokenProp.trim();
    }

    if (csrfToken && csrfToken.trim() !== '') {
      return csrfToken;
    }

    return refetchCsrf();
  };

  const formatConsecutivo = (n: number) => {
    return `#${String(n).padStart(3, '0')}`;
  };

  const mutation = useMutation<ReservaData, Error, void>({
    mutationFn: async (): Promise<ReservaData> => {
      setError(null);

      const csrf = await resolverTokenCsrf();
      const validation = CrearReservaInputSchema.safeParse({ csrf_token: csrf });
      if (!validation.success) {
        throw new Error('Token CSRF no encontrado. Recarga la página e intenta de nuevo.');
      }

      const resp = await fetch(apiUrl('reservar.php'), {
        method: 'POST',
        credentials: 'same-origin',
        headers: {
          'X-CSRF-Token': validation.data.csrf_token,
          Accept: 'application/json',
        },
      });

      const text = await resp.text();
      let json: unknown;
      try {
        json = JSON.parse(text || '{}');
      } catch {
        throw new Error('Respuesta inválida del servidor');
      }

      const parsed = ReservaResponseSchema.safeParse(json);
      if (!parsed.success) {
        const errMsg = (json as CrearReservaResponse)?.error ?? 'Respuesta no conforme';
        throw new Error(String(errMsg));
      }

      if (!parsed.data.success) {
        const err = parsed.data.error ?? 'Error en la reserva';
        throw new Error(err);
      }

      const data = parsed.data.data;
      if (!data) throw new Error('Datos de reserva ausentes');

      return data;
    },
    onSuccess: (data) => {
      setReserva(data);
    },
    onError: (err) => {
      setReserva(null);
      setError(err.message);
    },
  });

  const loading = mutation.isPending;

  /**
   * Reintenta la descarga del token CSRF. refetchCsrf() rechaza cuando el
   * servidor sigue caido; el error se ignora aqui a proposito porque el
   * estado del query (csrfError) es la unica fuente de verdad para la UI.
   */
  const reintentarCsrf = async (): Promise<void> => {
    setReintentandoCsrf(true);
    try {
      await refetchCsrf();
    } catch {
      // El mensaje se refleja via csrfError en el siguiente render.
    } finally {
      setReintentandoCsrf(false);
    }
  };

  // Sin token y con error: el skeleton se retira y aparece la tarjeta de error.
  if (csrfError && !csrfToken) {
    return (
      <div className="mx-auto max-w-2xl p-6">
        <TarjetaError
          titulo="Error de conexión"
          mensaje={`No se pudo obtener el token de seguridad: ${csrfError.message}`}
          onReintentar={() => {
            void reintentarCsrf();
          }}
          reintentando={reintentandoCsrf}
        />
      </div>
    );
  }

  // Primera carga del token: skeleton con las dimensiones reales del panel.
  if (csrfLoading && !csrfToken) {
    return <SkeletonPanelAprendiz />;
  }

  return (
    <section className="mx-auto max-w-2xl p-6">
      <div className="min-h-[200px] rounded-xl border border-[#CBD5E1] bg-white p-6 shadow-sm">
        <h1 className="mb-4 flex items-center gap-2 text-2xl font-semibold text-[#0B3B1E]">
          <Ticket aria-hidden="true" className="text-[#2e7d32]" />
          Reservar Ficha · SENA
        </h1>

        {error && (
          <div
            role="alert"
            className="mb-4 rounded-lg border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-900"
          >
            <strong className="font-semibold">Error:</strong> <span>{error}</span>
          </div>
        )}

        {!reserva && (
          <>
            <p className="mb-4 text-slate-600">
              Reserva tu almuerzo subsidiado por $2.000 COP.
            </p>
            <div className="flex gap-3">
              <button
                type="button"
                onClick={() => mutation.mutate()}
                disabled={loading}
                className="inline-flex items-center gap-2 rounded-lg bg-[#2e7d32] px-5 py-3 text-sm font-semibold text-white transition-colors hover:bg-[#1b5e20] focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-[#2e7d32] focus-visible:ring-offset-2 disabled:cursor-not-allowed disabled:opacity-60"
              >
                {loading ? (
                  <Loader2 className="animate-spin" size={18} aria-hidden="true" />
                ) : (
                  <QrCode size={18} aria-hidden="true" />
                )}
                {loading ? 'Reservando...' : 'Reservar Ficha Ahora'}
              </button>
            </div>
          </>
        )}

        {reserva && (
          <div className="mt-6">
            <div className="mb-4 rounded-lg border border-[#CBD5E1] bg-[#f2f8f3] p-4">
              <div className="font-mono text-lg font-semibold text-[#0B3B1E]">
                FICHA {formatConsecutivo(reserva.consecutivo)}
              </div>
              <div className="mt-1 text-sm text-slate-600">
                Estado: <strong className="font-semibold text-[#0B3B1E]">{reserva.estado}</strong>
              </div>
              <div className="text-sm text-slate-600">Fecha: {reserva.fecha}</div>
            </div>

            <div className="inline-block rounded-lg border border-[#CBD5E1] bg-white p-3">
              {reserva.qrBase64 ? (
                <img
                  src={reserva.qrBase64}
                  alt={`QR ficha ${reserva.consecutivo}`}
                  width={192}
                  height={192}
                  className="h-48 w-48 rounded-md"
                />
              ) : (
                <pre className="break-all text-xs text-slate-700">{reserva.qr_token}</pre>
              )}
            </div>

            <button
              type="button"
              onClick={() => {
                setReserva(null);
                setError(null);
              }}
              className="mt-4 inline-flex items-center gap-2 rounded-lg border border-[#CBD5E1] bg-white px-4 py-2 text-sm font-semibold text-slate-700 transition-colors hover:bg-slate-50 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-[#2e7d32] focus-visible:ring-offset-2"
            >
              <RotateCcw size={16} aria-hidden="true" />
              Limpiar
            </button>
          </div>
        )}
      </div>
    </section>
  );
};

export default AprendizPanel;
