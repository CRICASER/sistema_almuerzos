import { z } from 'zod';

/**
 * Envoltorio genérico de respuesta de API
 * { success: boolean, data?: T, error?: string, code?: string }
 */
export const ApiResponseEnvelope = <T extends z.ZodTypeAny>(dataSchema: T) =>
  z.object({
    success: z.boolean(),
    data: z.union([dataSchema, z.undefined()]),
    error: z.union([z.string().min(1), z.undefined()]),
    code: z.union([z.string().min(1), z.undefined()]),
  });

/**
 * Esquema de datos devueltos por crear reserva
 */
export const ReservaDataSchema = z.object({
  reservaId: z.number().int(),
  consecutivo: z.number().int(),
  fecha: z.string(),
  estado: z.string(),
  qrBase64: z.string(),
  qr_token: z.string(),
});

export const ReservaResponseSchema = ApiResponseEnvelope(ReservaDataSchema);
export type ReservaResponse = z.infer<typeof ReservaResponseSchema>;
export type ReservaData = z.infer<typeof ReservaDataSchema>;

/**
 * Esquema de input para crear reserva
 */
export const CrearReservaInputSchema = z.object({
  csrf_token: z.string().min(1),
});
export type CrearReservaInput = z.infer<typeof CrearReservaInputSchema>;

/**
 * Esquema de datos devueltos por canje
 */
export const CanjeDataSchema = z.object({
  reservaId: z.number().int(),
  id_usuario: z.number().int(),
  consecutivo: z.number().int(),
  nuevoEstado: z.string(),
  timestamp: z.string(),
});

export const CanjeResponseSchema = ApiResponseEnvelope(CanjeDataSchema);
export type CanjeResponse = z.infer<typeof CanjeResponseSchema>;
export type CanjeData = z.infer<typeof CanjeDataSchema>;

/**
 * Esquema de input para canjear
 */
export const CanjearQRInputSchema = z.object({
  qr_signed_token: z.string().min(1),
});
export type CanjearQRInput = z.infer<typeof CanjearQRInputSchema>;

