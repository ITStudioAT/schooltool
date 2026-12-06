const characters = {
    player: {
        body: new Path2D('M0-13C5-14 10-11 12-6C15-2 14 4 11 8Q10 10 7 11Q9 13 6 14Q3 14 1 12Q-1 13-4 12Q-6 14-9 13Q-11 12-9 10C-14 7-15 3-14-2C-13-8-9-12-3-12Q-2-14 0-13Z'),
        shade: new Path2D('M-13 3Q-7 10 0 10Q8 10 13 3Q11 9 7 11Q9 13 6 14Q3 14 1 12Q-1 13-4 12Q-6 14-9 13Q-11 12-9 10Q-12 8-13 3Z'),
        light: new Path2D('M-9-7Q-5-13 2-11Q4-10 2-9Q-4-10-7-6Q-10-5-9-7Z'),
        mouth: new Path2D('M-3.1 3.5Q0 5 3.1 3.5C3 8-3 8-3.1 3.5Z'),
        outline: '#804720', fill: '#ffc956', shadow: '#f0a336', highlight: '#ffeb9c', cheek: '#f08754', ink: '#4d3023',
        eyes: [[-4.3, -2.5, 2.85, 3.5], [4.1, -2.5, 2.85, 3.5]],
        cheeks: [[-7.5, 3], [7.2, 3]],
    },
    coral: {
        body: new Path2D('M-6-10Q-2-13-1-15Q5-14 5-8C10-7 13-3 13 2C13 7 10 10 6 11Q2 11-1 14Q-4 12-5 10C-11 9-14 5-13 0Q-13-7-8-9Q-8-11-6-10Z'),
        shade: new Path2D('M-13 2Q-8 9 0 8Q9 8 13 2Q12 8 6 11Q2 11-1 14Q-4 12-5 10Q-11 9-13 2Z'),
        light: new Path2D('M-10-5Q-9-8-5-9Q-2-10-1-12Q1-12 0-10Q-2-7-7-4Q-10-3-10-5Z'),
        mouth: new Path2D('M-2.7 4C-2.5 2.4 2.7 2.1 3 4C3.3 7.1-3 7.1-2.7 4Z'),
        outline: '#8a3750', fill: '#ff816c', shadow: '#e65e66', highlight: '#ffd0a3', cheek: '#ffb19a', ink: '#53283d',
        eyes: [[-4.5, -2.5, 2.7, 3.1], [3.1, -3.2, 2.8, 3.25]],
        cheeks: [[-7.7, 2.4], [6.9, 1.8]],
    },
    lilac: {
        body: new Path2D('M-12 0Q-11-5-6-8Q-4-13 0-12Q1-11 4-9Q8-9 10-5Q11-2 15-2Q14 3 10 4C10 8 6 11 2 11Q0 15-4 13Q-6 11-6 9Q-11 9-14 6Q-16 4-12 0Z'),
        shade: new Path2D('M-14 4Q-10 7-6 7Q5 10 12 3L10 4C10 8 6 11 2 11Q0 15-4 13Q-6 11-6 9Q-12 9-14 4Z'),
        light: new Path2D('M-8-5Q-6-9-2-10Q1-11 1-9Q0-8-4-7Q-7-4-8-5Z'),
        mouth: new Path2D('M-3.7 4.5Q-0.8 6.4 2.3 3.5Q1.5 7.8-1 7Q-3 6.9-3.7 4.5Z'),
        outline: '#523777', fill: '#b997f4', shadow: '#9870d9', highlight: '#e5d1ff', cheek: '#eab2f2', ink: '#452f62',
        eyes: [[-5, -0.75, 2.8, 2.9], [2.6, -1.6, 2.9, 3.15]],
        cheeks: [[-8.3, 3.5], [6.4, 2.2]],
    },
}

function oval(context, x, y, rx, ry, color) {
    context.fillStyle = color
    context.beginPath()
    context.ellipse(x, y, rx, ry, 0, 0, Math.PI * 2)
    context.fill()
}

export function paintGhostManCharacter(context, type, x, y, scale = 1, gazeX = 0, gazeY = 0) {
    const design = characters[type]
    context.save()
    context.translate(x, y)
    context.scale(scale, scale)
    context.lineJoin = 'round'
    context.fillStyle = design.fill
    context.fill(design.body)
    context.fillStyle = design.shadow
    context.fill(design.shade)
    context.fillStyle = design.highlight
    context.fill(design.light)
    context.strokeStyle = design.outline
    context.lineWidth = 1.05
    context.stroke(design.body)

    for (const [cx, cy] of design.cheeks) oval(context, cx, cy, 1.35, 0.75, design.cheek)
    for (const [cx, cy, width, height] of design.eyes) {
        oval(context, cx, cy, width, height, '#fffdf1')
        const pupilX = cx + gazeX * 0.85
        const pupilY = cy + 0.35 + gazeY * 0.7
        oval(context, pupilX, pupilY, 1.28, 1.67, '#233044')
        oval(context, pupilX - 0.38, pupilY - 0.59, 0.34, 0.36, '#ffffff')
    }

    context.fillStyle = design.ink
    context.fill(design.mouth)
    context.restore()
}
