const express = require('express');
const router = express.Router();
const { Op } = require('sequelize');
const JobOrder = require('../models/JobOrder');
const JobOrderHistory = require('../models/JobOrderHistory');
const Client = require('../models/Client');
const Invoice = require('../models/Invoice');
const Job = require('../models/Job');
const { triggerWebhook } = require('../services/webhook');

const STATUSES = [
    'DP_MASUK', 'PROSES_DESAIN', 'REVIEW_DESAIN', 'REVISI_DESAIN',
    'ANTRI_CUTTING', 'PROSES_CUTTING', 'FINISHING', 'QC',
    'SIAP_JEMPUT', 'DIJEMPUT', 'SELESAI'
];

// Helper to clean empty values
const cleanData = (data) => {
    const cleaned = {};
    for (const [key, value] of Object.entries(data)) {
        if (key === '__proto__' || key === 'constructor' || key === 'prototype') continue;
        if (value === '' || value === undefined) {
            cleaned[key] = null;
        } else {
            cleaned[key] = value;
        }
    }
    return cleaned;
};

// Generate order number: JO-YYYYMMDD-XXX
const generateOrderNumber = async () => {
    const today = new Date();
    const prefix = `JO-${today.getFullYear()}${String(today.getMonth() + 1).padStart(2, '0')}${String(today.getDate()).padStart(2, '0')}`;
    const count = await JobOrder.count({
        where: { order_number: { [Op.like]: `${prefix}%` } }
    });
    return `${prefix}-${String(count + 1).padStart(3, '0')}`;
};

// GET /stats - Dashboard statistics
router.get('/stats', async (req, res) => {
    try {
        const all = await JobOrder.findAll({ where: { status: { [Op.ne]: 'DELETE' } } });
        const today = new Date(); today.setHours(0, 0, 0, 0);

        const total = all.length;
        const active = all.filter(j => j.status !== 'SELESAI').length;
        const overdue = all.filter(j => j.status !== 'SELESAI' && j.deadline && new Date(j.deadline) < today).length;
        const done = all.filter(j => j.status === 'SELESAI').length;
        const readyPickup = all.filter(j => j.status === 'SIAP_JEMPUT').length;
        const totalOmzet = all.reduce((s, j) => s + (parseFloat(j.total_price) || 0), 0);
        const belumLunas = all.filter(j => !j.is_paid).reduce((s, j) => s + ((parseFloat(j.total_price) || 0) - (parseFloat(j.dp_amount) || 0)), 0);

        // Status breakdown for donut chart
        const statusBreakdown = {};
        STATUSES.forEach(s => { statusBreakdown[s] = 0; });
        all.forEach(j => {
            if (statusBreakdown[j.status] !== undefined) statusBreakdown[j.status]++;
        });

        // Priority breakdown
        const priorityBreakdown = { urgent: 0, high: 0, normal: 0, low: 0 };
        all.filter(j => j.status !== 'SELESAI').forEach(j => {
            if (priorityBreakdown[j.priority] !== undefined) priorityBreakdown[j.priority]++;
        });

        // CNC Jobs - sync all statuses from Jobs table
        const cncAll = await Job.findAll({ attributes: ['status'] });
        let cncPending = 0, cncInProgress = 0, cncDone = 0, cncPaused = 0, cncAlarm = 0, cncError = 0, cncCancelled = 0;
        cncAll.forEach(j => {
            if (j.status === 'PENDING') cncPending++;
            else if (j.status === 'IN_PROGRESS') cncInProgress++;
            else if (j.status === 'PAUSED') { cncInProgress++; cncPaused++; }
            else if (j.status === 'ALARM') { cncInProgress++; cncAlarm++; }
            else if (j.status === 'ERROR') { cncInProgress++; cncError++; }
            else if (j.status === 'DONE') cncDone++;
            else if (j.status === 'CANCELLED') cncCancelled++;
        });
        const cncTotal = cncAll.length;
        const cncActive = cncPending + cncInProgress;
        statusBreakdown['ANTRI_CUTTING'] = (statusBreakdown['ANTRI_CUTTING'] || 0) + cncPending;
        statusBreakdown['PROSES_CUTTING'] = (statusBreakdown['PROSES_CUTTING'] || 0) + cncInProgress;
        statusBreakdown['SELESAI'] = (statusBreakdown['SELESAI'] || 0) + cncDone;

        // Job order deleted count
        const deletedCount = await JobOrder.count({ where: { status: 'DELETE' } });

        res.json({
            total: total + cncTotal, active: active + cncActive, overdue, done: done + cncDone, readyPickup,
            totalOmzet, belumLunas: belumLunas > 0 ? belumLunas : 0,
            statusBreakdown, priorityBreakdown,
            cncPending, cncInProgress, cncDone, cncPaused, cncAlarm, cncError, cncCancelled, cncTotal,
            deletedCount
        });
    } catch (error) {
        res.status(500).json({ error: error.message });
    }
});

// GET / - List all job orders
router.get('/', async (req, res) => {
    try {
        const { status, payment, search, page = 1, limit = 50 } = req.query;
        const where = { status: { [Op.ne]: 'DELETE' } };

        if (status) where.status = status;
        if (payment === 'lunas') where.is_paid = true;
        if (payment === 'belum') where.is_paid = false;
        if (search) {
            where[Op.or] = [
                { customer_name: { [Op.like]: `%${search}%` } },
                { job_name: { [Op.like]: `%${search}%` } },
                { order_number: { [Op.like]: `%${search}%` } }
            ];
        }

        const offset = (parseInt(page) - 1) * parseInt(limit);
        const { rows, count } = await JobOrder.findAndCountAll({
            where,
            include: [
                { model: Client, attributes: ['id', 'name', 'phone', 'email', 'address'], required: false },
                { model: Invoice, attributes: ['id', 'invoice_number', 'status', 'total', 'balance_due'], required: false }
            ],
            order: [['createdAt', 'DESC']],
            limit: parseInt(limit),
            offset
        });

        res.json({ data: rows, total: count, page: parseInt(page), totalPages: Math.ceil(count / parseInt(limit)) });
    } catch (error) {
        res.status(500).json({ error: error.message });
    }
});

// GET /cnc-jobs - Get all CNC Jobs (mapped to dashboard statuses)
router.get('/cnc-jobs', async (req, res) => {
    try {
        const { status } = req.query;
        const where = {};
        // Map dashboard status filter to CNC statuses
        if (status === 'ANTRI_CUTTING') where.status = 'PENDING';
        else if (status === 'PROSES_CUTTING') where.status = { [Op.in]: ['IN_PROGRESS', 'PAUSED', 'ALARM', 'ERROR'] };
        else if (status === 'SELESAI') where.status = 'DONE';
        // If no filter, return all non-CANCELLED
        else if (!status) where.status = { [Op.ne]: 'CANCELLED' };

        const cncJobs = await Job.findAll({
            where,
            include: [{ model: require('../models/CutHistory'), as: 'cutHistory', required: false }],
            order: [['createdAt', 'DESC']]
        });
        res.json(cncJobs);
    } catch (error) {
        res.status(500).json({ error: error.message });
    }
});

// GET /:id - Detail with history
router.get('/:id', async (req, res) => {
    try {
        const job = await JobOrder.findByPk(req.params.id, {
            include: [
                { model: Client, required: false },
                { model: Invoice, required: false },
                { model: JobOrderHistory, as: 'history', order: [['createdAt', 'ASC']] }
            ]
        });
        if (!job || job.status === 'DELETE') return res.status(404).json({ error: 'Job order not found' });
        res.json(job);
    } catch (error) {
        res.status(500).json({ error: error.message });
    }
});

// POST / - Create job order
router.post('/', async (req, res) => {
    try {
        const data = cleanData(req.body);
        data.order_number = await generateOrderNumber();
        if (!data.status) data.status = 'DP_MASUK';
        if (!data.date_in) data.date_in = new Date().toISOString().split('T')[0];

        const job = await JobOrder.create(data);

        // Create initial history
        await JobOrderHistory.create({
            job_order_id: job.id,
            from_status: null,
            to_status: job.status,
            changed_by: req.user?.name || 'System',
            note: 'Job order dibuat'
        });

        const full = await JobOrder.findByPk(job.id, {
            include: [{ model: Client, required: false }, { model: Invoice, required: false }]
        });

        req.io.emit('joborder_updated', { type: 'create', joborder: full });
        triggerWebhook('create_joborder', { joborder: full });
        res.status(201).json(full);
    } catch (error) {
        res.status(500).json({ error: error.message });
    }
});

// PUT /:id - Update job order
router.put('/:id', async (req, res) => {
    try {
        const job = await JobOrder.findByPk(req.params.id);
        if (!job || job.status === 'DELETE') return res.status(404).json({ error: 'Job order not found' });

        const data = cleanData(req.body);
        const oldStatus = job.status;

        await job.update(data);

        // Log status change if changed
        if (data.status && data.status !== oldStatus) {
            await JobOrderHistory.create({
                job_order_id: job.id,
                from_status: oldStatus,
                to_status: data.status,
                changed_by: req.user?.name || 'System',
                note: data.status_note || 'Status diperbarui'
            });
        }

        const full = await JobOrder.findByPk(job.id, {
            include: [
                { model: Client, required: false },
                { model: Invoice, required: false },
                { model: JobOrderHistory, as: 'history', order: [['createdAt', 'ASC']] }
            ]
        });

        req.io.emit('joborder_updated', { type: 'update', joborder: full });

        if (data.status === 'DELETE') {
            triggerWebhook('delete_joborder', { joborder: full });
        } else {
            triggerWebhook('update_joborder', { joborder: full });
        }

        res.json(full);
    } catch (error) {
        res.status(500).json({ error: error.message });
    }
});

// PUT /:id/advance - Advance status to next step
router.put('/:id/advance', async (req, res) => {
    try {
        const job = await JobOrder.findByPk(req.params.id);
        if (!job || job.status === 'DELETE') return res.status(404).json({ error: 'Job order not found' });

        const currentIdx = STATUSES.indexOf(job.status);
        if (currentIdx === -1 || currentIdx >= STATUSES.length - 1) {
            return res.status(400).json({ error: 'Status sudah di tahap akhir' });
        }

        const oldStatus = job.status;
        const newStatus = STATUSES[currentIdx + 1];

        await job.update({ status: newStatus });

        await JobOrderHistory.create({
            job_order_id: job.id,
            from_status: oldStatus,
            to_status: newStatus,
            changed_by: req.user?.name || 'System',
            note: req.body.note || 'Status dinaikkan'
        });

        const full = await JobOrder.findByPk(job.id, {
            include: [
                { model: Client, required: false },
                { model: Invoice, required: false },
                { model: JobOrderHistory, as: 'history', order: [['createdAt', 'ASC']] }
            ]
        });

        req.io.emit('joborder_updated', { type: 'update', joborder: full });
        triggerWebhook('update_joborder', { joborder: full });
        res.json(full);
    } catch (error) {
        res.status(500).json({ error: error.message });
    }
});

// DELETE /:id - Soft delete
router.delete('/:id', async (req, res) => {
    try {
        const job = await JobOrder.findByPk(req.params.id);
        if (!job) return res.status(404).json({ error: 'Job order not found' });

        const oldStatus = job.status;
        await job.update({ status: 'DELETE' });

        await JobOrderHistory.create({
            job_order_id: job.id,
            from_status: oldStatus,
            to_status: 'DELETE',
            changed_by: req.user?.name || 'System',
            note: 'Job order dihapus'
        });

        req.io.emit('joborder_updated', { type: 'delete', id: job.id });
        triggerWebhook('delete_joborder', { joborder: job });
        res.json({ message: 'Job order deleted' });
    } catch (error) {
        res.status(500).json({ error: error.message });
    }
});

module.exports = router;
