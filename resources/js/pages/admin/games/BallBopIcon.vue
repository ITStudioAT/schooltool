<template>
    <span class="bop-icon" aria-hidden="true">
        <span class="bop-icon__ball bop-icon__ball--violet"></span>
        <span class="bop-icon__ball bop-icon__ball--aqua"></span>
        <span class="bop-icon__ball bop-icon__ball--amber"></span>
    </span>
</template>

<style scoped>
.bop-icon {
    display: inline-block;
    position: relative;
    flex: none;
    width: 1em;
    height: 1em;
    vertical-align: middle;
}

.bop-icon::after {
    content: "";
    position: absolute;
    top: .71em;
    left: .76em;
    width: .18em;
    height: .05em;
    border-radius: 1em;
    background: #347d83;
    transform: rotate(-48deg);
}

.bop-icon__ball {
    position: absolute;
    width: var(--diameter);
    height: var(--diameter);
    border: .025em solid var(--edge);
    border-radius: 50%;
    background: radial-gradient(circle at 31% 25%, var(--light), var(--color) 46%, var(--shade) 90%);
}

.bop-icon__ball--violet {
    --diameter: .35em;
    --light: #f0daff;
    --color: #b183ee;
    --shade: #7747bc;
    --edge: #523285;
    top: .29em;
    left: .08em;
}

.bop-icon__ball--aqua {
    --diameter: .42em;
    --light: #d3fff2;
    --color: #47d9bb;
    --shade: #149184;
    --edge: #155e63;
    top: .08em;
    left: .49em;
}

.bop-icon__ball--amber {
    --diameter: .54em;
    --light: #fff3ae;
    --color: #ffca58;
    --shade: #e58427;
    --edge: #99511b;
    top: .42em;
    left: .24em;
}
</style>
